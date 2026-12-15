# LeadStream Backend

Cloud Run service that issues HTTP-set first-party cookies on behalf of WP sites running the LeadStream plugin, and ingests attribution events into Firestore.

## Why this exists

Browsers (Safari ITP especially) cap DOM-set cookies (`document.cookie =`) at 7 days from creation. HTTP-set first-party cookies (via `Set-Cookie` response header) follow a more lenient inactivity rule and survive longer for active visitors. The plugin's `class-rest.php` already does this on the WordPress site itself, but on cached pages the WP REST endpoint never runs and we lose the long-lived cookie.

This service runs on a CNAMEd subdomain of each beta site (e.g. `relay.timberbrookmarketing.com`). Because the subdomain shares the registrable domain, the browser accepts `Set-Cookie` with `Domain=.timberbrookmarketing.com` as first-party. The plugin's `capture.js` makes one cross-origin POST to this service per pageview; the response sets the long-lived cookies.

## Routes

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/health` | none | Liveness probe (`/healthz` is intercepted by Cloud Run's GFE, hence `/health`) |
| GET | `/ls.js` | none | Standalone install: the one-tag script (`src/public/ls.js`), cached for an hour |
| POST | `/v1/cookie` | License key + Origin check | Issues `Set-Cookie` for the parent domain |
| POST | `/v1/events` | License key | Ingests attribution events into Firestore |
| POST | `/v1/collect` | Site key + Origin check | Standalone install: records a page visit as a touch, recovers the source behind Direct, sets the visitor and attribution cookies |
| POST | `/v1/identify` | Site key + site secret (bearer) | Standalone install: returns a visitor's full journey with each model's credit, for the site's form handler |
| POST | `/v1/tasks/uploads` | Tasks secret (bearer) | Sends the queued Google Ads conversion uploads; for a scheduler job |

Auth is currently a stub: any non-empty `Authorization: Bearer <key>` or `X-License-Key` header is accepted. Real Freemius integration lands in plugin v0.13.x.

## Installing without WordPress

The source logic lives in `src/lib/` (`classifier.js`, `recovery.js`, `attribution.js`). The classifier and the models are ports of the plugin's PHP; both runtimes must pass `shared/attribution-cases.json` (`npm test` here, `SharedCasesTest.php` in the plugin). Change the two together.

### The tag

```html
<script async src="https://relay.example.com/ls.js" data-site="SITE_KEY"></script>
```

The script (`src/public/ls.js`, built from the plugin's `capture.js`) holds no source logic. It posts the page URL and referrer to `/v1/collect` on whatever host served it, then fills hidden form fields from the cookies the backend set. It only ever writes to hidden inputs. It also adds the attribution fields to POST forms that lack them (not to GET forms or forms with a password field); `data-inject="off"` turns that off. `data-debug` logs to the console.

Bot visits are not stored. `/v1/collect` answers `{ "captured": false, "bot": true }` and sets no cookies when the User-Agent names a crawler or testing tool (`src/lib/bots.js`), and the script does not call the backend at all in a browser driven by automation (`navigator.webdriver`). A bot that copies a normal browser's User-Agent still gets through.

For a site's own form code: `window.leadstream.ready` (a Promise) and `window.leadstream.visitorId()`. A server-side form handler on the same domain does not need either; it can read the `leadstream_visitor` cookie from the request and send it to `/v1/identify`.

Two ways to serve it:

- **Relay subdomain** (`relay.<site>`, CNAME to this service). Simple, but Safari's CNAME cloaking defense caps cookies at 7 days when they are set by a subdomain whose CNAME points at a third party (here `ghs.googlehosted.com`) and differs from the page's own. See https://webkit.org/blog/11338/cname-cloaking-and-web-privacy/.
- **Same-origin rewrite** (the site proxies a path such as `/ls/*` to this service, tag src `/ls/ls.js`). Cookies are then set by the site's own host and keep their full lifetime. Prefer this where the site can do it.

`npm run demo` starts a local test page for both modes (see `dev/demo.js`).

### Site config

A site is one Firestore doc, `sites/{site_key}`:

| Field | Purpose |
|---|---|
| `domains` | Registrable domains the site runs on, e.g. `["timberbrookmarketing.com"]`. `/v1/collect` only accepts requests whose Origin is one of these or a subdomain. |
| `secret_sha256` | SHA-256 hex of the site secret. The site's server sends the secret itself as the bearer token to `/v1/identify`. Never put the secret in the browser. |
| `lookback_days` | Optional, default 30. How far back an earlier touch can explain a Direct visit. |
| `campaign_pages` | Optional. `[{ path, source, medium, campaign }]` for landing pages that only live in an email or an ad. |
| `attribution_model` | Optional, `last` (default) or `first`. Decides whether a new touch replaces the attribution cookies. |
| `cookie_days` | Optional, default 30. Lifetime of the attribution cookies. The visitor cookie always lasts 365 days. |

The site key is public (it ships in the script tag). The secret is not.

Touches are stored in `sites/{site_key}/touches`, identified form fills in `sites/{site_key}/leads` (the email is stored only as a SHA-256 hash).

### One person, several devices

When `/v1/identify` is given an email, it looks up every visitor ID that the same email has filled a form from on this site (matched on the hash) and returns their touches as one journey. A Direct visit on one device can then be recovered as a return visit from a source seen on another. The response and the lead carry `visitor_ids`: every visitor ID in the journey, the current one first. Up to 10 visitor IDs are joined per email. A device that has never submitted a form with that email is not linked, unless the Mailchimp link below ties it in.

### Mailchimp link

Mailchimp knows two things about a form fill's email that the visitor cookie may not. With the link on, `/v1/identify` asks for both and builds them into the journey:

1. **The device that clicked the email.** Mailchimp adds `mc_eid` to campaign links (with e-commerce link tracking on). That value is the address's `unique_email_id`, so a visitor whose touch carries it is the same person and joins the journey, even from a device that never filled a form.
2. **Clicks the cookie never saw.** Each campaign click to one of the site's `domains`, inside `lookback_days`, is checked against the touches:
   - a touch within five minutes after it that already has a source: nothing is added
   - a touch within five minutes after it that is unexplained Direct: that touch is recovered as `mailchimp` / `email`, reason `email_click`, with the campaign title
   - no touch near it: the click joins the journey as a `mailchimp` / `email` touch with the campaign title and the clicked link as its page

It is on for a site when both are set:

- `"mailchimp": { "audience_id": "abc123def4" }` in the site config
- the site's Mailchimp API key in the `LEADSTREAM_MAILCHIMP_KEYS` env var, a JSON object keyed by site key: `{"<site_key>": "<api key>"}`. Keep it in a secret, not a plain env var.

The lead doc records what the link changed in `mailchimp`: `member` (the address is in the audience), `visitors_linked`, `clicks_added` and `directs_recovered`.

The form handler is waiting on the journey, so both Mailchimp requests (the member, and its last 50 click events) share a 1.2 second limit. A failed or timed-out request is logged as `mailchimp_lookup_failed`. A timeout, a refusal or an address that is not in the audience leaves the journey as it would be without the link. The address goes to Mailchimp only as the MD5 hash the Mailchimp API uses to name a member, and only to the account that already holds it.

### Google Ads offline conversions

A form fill whose journey holds a Google ad click (`gclid`, `gbraid` or `wbraid`) can be sent to Google Ads as a conversion on that click. It is on for a site when its config has a `google_ads` block:

```json
"google_ads": {
  "customer_id": "123-456-7890",
  "conversion_actions": { "Quote request": "111111111", "default": "222222222" }
}
```

| Field | Meaning |
|---|---|
| `customer_id` | The Google Ads account that owns the conversion actions. |
| `conversion_actions` | Form name (the `form` sent to `/v1/identify`) to conversion action ID. `default` covers every other form; without it, unmapped forms upload nothing. The actions must be of the "import from clicks" type. |
| `login_customer_id` | Optional. The account the service's Google identity is a user of, when that is a manager account rather than `customer_id`. |
| `value`, `currency` | Optional. Sent with every conversion when both are set. |
| `validate_only` | Optional. `true` asks Google to check each request and record nothing. |

How it works:

1. `/v1/identify` queues one upload per lead in the top-level `uploads` collection (`{site_key}_{lead_id}`). That collection is also the log: each doc ends as `sent` (with Google's request ID), `validated` or `failed` (with Google's error).
2. `POST /v1/tasks/uploads` sends what is pending. Run it from a scheduler job every few minutes with the tasks secret as the bearer token. The service only knows the secret's SHA-256 hex, in the `LEADSTREAM_TASKS_SECRET_SHA256` env var; the route answers 401 until that is set.
3. A rate limit, a server error or a network failure is retried on the next runs, up to 5 attempts. Any other refusal fails at once.

The lead ID is sent as the transaction ID, so a retry never counts a fill twice. Only the click ID is sent; no email leaves the service.

Uploads use Google's Data Manager API (`events:ingest`), not the Google Ads API, which stopped accepting click conversion uploads from developer tokens without earlier use on 2026-06-15. Two things must be true before the first upload: the Data Manager API is enabled in the service's Google Cloud project, and the service account the service runs as is a user on the Google Ads account (or on a manager account named in `login_customer_id`). No developer token or OAuth refresh token is needed.

The WordPress plugin has its own, older uploader that still calls the Google Ads API. It is not changed here.

### BigQuery

For reports, `/v1/identify` also writes each form fill's journey to BigQuery: one row per touch in `<dataset>.journey_touches`, carrying the lead, the raw and recovered source, and the touch's credit under each model (`credit_first`, `credit_last`, `credit_linear`, `credit_position`, `credit_time`). Summing a credit column by source gives leads by source under that model.

It is on when the `LEADSTREAM_BQ_DATASET` env var names a dataset in the service's own project (`cloudbuild.yaml` sets it to `leadstream`). Firestore stays the record: if the insert fails, the error is logged as `bigquery_insert_failed` and the form fill still gets its journey.

One-time setup per project (the schema is `bigquery/journey_touches.json`):

```bash
bq --project_id=<project> mk --dataset --location=US leadstream
bq --project_id=<project> mk --table --time_partitioning_field=lead_created_at leadstream.journey_touches bigquery/journey_touches.json
bq --project_id=<project> query --use_legacy_sql=false 'GRANT `roles/bigquery.dataEditor` ON SCHEMA leadstream TO "serviceAccount:leadstream-cloudrun@<project>.iam.gserviceaccount.com"'
```

## Local dev

```bash
cd backend
npm install
npm run dev
```

Service runs on `http://localhost:8080` with `console.log` instead of Firestore writes (no credentials required for local dev). Touches and leads are kept in memory, and site config comes from the `LEADSTREAM_SITES` env var (JSON keyed by site key, same fields as the Firestore doc).

`npm test` runs the shared cases, the route tests and the BigQuery row tests.

## Deploy to leadstream-dev

The GCP project, billing, APIs, Firestore database, runtime service account, and Artifact Registry repo are already provisioned. To deploy:

```powershell
cd C:\Users\User\Projects\leadstream\backend
gcloud builds submit --project=leadstream-dev --config=cloudbuild.yaml `
  --substitutions=COMMIT_SHA=$(git rev-parse --short HEAD) .
```

`COMMIT_SHA` is the image tag. Cloud Build only fills it in for builds started by a repo trigger, so a manual `gcloud builds submit` has to pass it or the build fails on an empty tag.

Cloud Build will build the image, push to Artifact Registry, and deploy to Cloud Run with the runtime service account. First deployment takes ~3-5 minutes; subsequent deploys ~1-2 minutes.

After the first deploy, get the service URL:

```powershell
gcloud run services describe leadstream-backend --project=leadstream-dev --region=us-central1 --format="value(status.url)"
```

That URL is the default Cloud Run URL (e.g. `https://leadstream-backend-xyz-uc.a.run.app`). It works for testing but does not allow setting cookies on client domains — the CNAME step below is what unlocks that.

## Per-site CNAME setup

For the cookie issuance to actually defeat ITP, the service must be reachable on a subdomain of each beta site so Set-Cookie can target the parent domain.

Map a custom domain in Cloud Run for each site:

```powershell
gcloud run domain-mappings create --service=leadstream-backend `
  --domain=relay.timberbrookmarketing.com `
  --project=leadstream-dev --region=us-central1
```

Cloud Run will return DNS records you need to add at the site's DNS provider. Typically two:
- An `A` record on `relay.timberbrookmarketing.com` pointing at Google's load balancer IP
- An `AAAA` record for IPv6
- Or, simpler, a `CNAME` to `ghs.googlehosted.com.` if the parent zone supports CNAMEs at non-apex names

After DNS propagates (5-30 min), Google issues a managed TLS cert automatically. Verify with:

```powershell
curl https://relay.timberbrookmarketing.com/health
```

Repeat for each beta site:
- `relay.timberbrookmarketing.com`
- `relay.ascendpropertymanagement.co`
- `relay.controlstation.com`
- `relay.nexeris.us`
- `relay.nolimitcarts.com` (when 2.6 ships and we onboard nolimitcarts)

## Plugin configuration per site

In each WP site's **LeadStream → Settings → Backend**:
- **Backend URL**: `https://relay.<that-site>` (the CNAMEd subdomain)
- **License key**: any non-empty value for now; real keys when Freemius lands

The plugin will then POST events to `<backend>/v1/events` and have the browser hit `<backend>/v1/cookie` for ITP-safe cookie issuance.

## Promoting to staging / prod

`leadstream-dev` is for active development. When the service stabilizes:

```powershell
# Provision leadstream-staging the same way leadstream-dev was
gcloud projects create leadstream-staging --name="LeadStream Staging"
gcloud billing projects link leadstream-staging --billing-account=<BILLING_ACCOUNT_ID>
gcloud services enable run.googleapis.com cloudbuild.googleapis.com `
  artifactregistry.googleapis.com firestore.googleapis.com `
  iam.googleapis.com secretmanager.googleapis.com --project=leadstream-staging
# ... and the rest of the dev setup steps from memory ...

# Then deploy:
gcloud builds submit --project=leadstream-staging --config=cloudbuild.yaml `
  --substitutions=COMMIT_SHA=$(git rev-parse --short HEAD) .
```

`leadstream-prod` already exists (it holds the Google Ads OAuth client). Before deploying the backend there:
1. Migrate billing from personal to `Timberbrook Marketing (Clients)`
2. Run the same setup steps as dev (Firestore, SA, Artifact Registry)
3. `gcloud builds submit --project=leadstream-prod ...`

## Cost

Cloud Run + Firestore at beta scale (5 sites, ~few hundred events/day each):
- Cloud Run: free tier covers it (2M requests/month free)
- Firestore: free tier covers it (50k reads/20k writes/day, 1GB storage)
- Cloud Build: 120 free build-minutes/day (we use ~2 per deploy)
- Artifact Registry: ~$0.10/month for image storage

Realistic cost at this scale: $0-5/month total. Scales linearly with traffic.
