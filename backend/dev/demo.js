/**
 * Local demo for the standalone script. Not shipped (the Dockerfile copies
 * src/ only).
 *
 *   npm run demo
 *   open http://www.app.localhost:8791/        script served same-origin
 *   open http://www.app.localhost:8791/relay   script served from relay.app.localhost
 *
 * Runs the real backend with the in-memory store and one demo site, plus a
 * test page and a /demo/journey route that plays the part of a site's form
 * handler (it calls /v1/identify with the site secret).
 */

'use strict';

const crypto = require('node:crypto');

const PORT = process.env.PORT || 8791;
const SITE = 'site_demo_local';
const SECRET = 'demo-secret-local-only';

delete process.env.GOOGLE_CLOUD_PROJECT;
process.env.LEADSTREAM_SITES = JSON.stringify({
  [SITE]: {
    domains: ['app.localhost'],
    secret_sha256: crypto.createHash('sha256').update(SECRET).digest('hex'),
    campaign_pages: [{ path: '/lp/fall-webinar', source: 'mailchimp', medium: 'email', campaign: 'fall-webinar' }],
  },
});

const { app } = require('../src/index');

function page(scriptSrc) {
  return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>LeadStream standalone demo</title>
<style>
  body { font: 15px/1.5 system-ui, sans-serif; max-width: 860px; margin: 32px auto; padding: 0 16px; color: #182420; }
  h1 { font-size: 22px; } h2 { font-size: 16px; margin-top: 28px; }
  form { border: 1px solid #d8d3c7; border-radius: 8px; padding: 12px; margin: 8px 0; }
  pre { background: #f4f1ea; padding: 12px; border-radius: 8px; overflow: auto; font-size: 13px; }
  a { margin-right: 14px; }
</style>
<script async src="${scriptSrc}" data-site="${SITE}" data-debug></script>
</head>
<body>
<h1>LeadStream standalone demo</h1>
<p>Script: <code>${scriptSrc}</code></p>

<h2>Arrive as</h2>
<p>
  <a id="as-ad" href="?gclid=demo-123&amp;utm_campaign=brand">a Google ad click</a>
  <a id="as-mailchimp" href="?mc_cid=abc123">a Mailchimp click with no UTMs</a>
  <a id="as-internal" href="?page=2">an internal link</a>
  <a id="as-campaign" href="/lp/fall-webinar">a campaign-only page</a>
</p>

<h2>State</h2>
<pre id="state">waiting for the script</pre>

<h2>POST form with its own hidden fields</h2>
<form id="post-form" method="post" action="/demo/echo">
  <input type="text" name="referrer_name" value="typed by the visitor">
  <input type="hidden" name="utm_source">
  <input type="hidden" name="ls_click_id_type">
  <input type="hidden" name="gclid">
  <input type="hidden" name="fbclid">
  <input type="hidden" name="leadstream_visitor">
  <button>Send</button>
</form>

<h2>Search form (GET) and sign-in form: never injected</h2>
<form id="get-form" method="get" action="/"><input name="q"><button>Search</button></form>
<form id="login-form" method="post" action="/demo/echo"><input type="password" name="password"><button>Sign in</button></form>

<h2>Form added after load</h2>
<button id="add-form" type="button">Add a form</button>
<div id="late"></div>

<h2>Journey, as a site's form handler gets it</h2>
<button id="show-journey" type="button">Show my journey</button>
<pre id="journey"></pre>

<script>
  function fields(form) {
    var out = {};
    form.querySelectorAll('input').forEach(function (i) {
      out[i.name + (i.getAttribute('data-leadstream-injected') ? ' (injected)' : '')] = i.value;
    });
    return out;
  }
  function show() {
    var state = { visitorId: window.leadstream ? window.leadstream.visitorId() : null, cookies: {}, forms: {} };
    document.cookie.split('; ').forEach(function (c) {
      if (c.indexOf('leadstream_') === 0) state.cookies[c.split('=')[0]] = decodeURIComponent(c.split('=').slice(1).join('='));
    });
    document.querySelectorAll('form').forEach(function (f) { state.forms[f.id] = fields(f); });
    document.getElementById('state').textContent = JSON.stringify(state, null, 2);
  }
  document.getElementById('add-form').onclick = function () {
    document.getElementById('late').innerHTML = '<form id="late-form" method="post" action="/demo/echo"><input type="hidden" name="form_fields[utm_medium]"><button>Send</button></form>';
    setTimeout(show, 50);
  };
  document.getElementById('show-journey').onclick = function () {
    fetch('/demo/journey?self_reported=' + encodeURIComponent('A colleague told me'))
      .then(function (r) { return r.json(); })
      .then(function (j) { document.getElementById('journey').textContent = JSON.stringify(j, null, 2); });
  };
  var wait = setInterval(function () {
    if (!window.leadstream) return;
    clearInterval(wait);
    window.leadstream.ready.then(function () { setTimeout(show, 50); });
  }, 20);
</script>
</body>
</html>`;
}

app.get(['/', '/lp/fall-webinar'], (_req, res) => res.type('html').send(page('/ls.js')));
app.get('/relay', (_req, res) => res.type('html').send(page(`http://relay.app.localhost:${PORT}/ls.js`)));

// What a site's form handler does: read the visitor cookie, ask for the journey.
app.get('/demo/journey', async (req, res) => {
  const match = (req.get('cookie') || '').match(/leadstream_visitor=([^;]+)/);
  const response = await fetch(`http://127.0.0.1:${PORT}/v1/identify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + SECRET },
    body: JSON.stringify({
      site_key: SITE,
      visitor_id: match ? match[1] : '',
      email: 'demo@example.com',
      self_reported: req.query.self_reported,
      form: 'Demo form',
    }),
  });
  res.status(response.status).json(await response.json());
});

// Stands in for a form endpoint or a CRM webhook: logs what it was sent.
app.post('/demo/echo', (req, res) => {
  console.log('demo_echo', JSON.stringify(req.body, null, 2));
  res.json({ ok: true, received: req.body });
});

app.listen(PORT, () => {
  console.log(`LeadStream demo: http://www.app.localhost:${PORT}/ and http://www.app.localhost:${PORT}/relay`);
});
