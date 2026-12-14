/**
 * Source classifier. Pure logic, no I/O. A port of
 * plugin/includes/class-classifier.php; both must pass the cases in
 * shared/attribution-cases.json, so change them together.
 *
 * Precedence for source/medium: explicit UTM > click ID > referrer > direct.
 */

'use strict';

const CLICK_IDS = [
  { param: 'gclid', source: 'google', medium: 'cpc' },
  { param: 'dclid', source: 'google', medium: 'display' },
  { param: 'gbraid', source: 'google', medium: 'cpc' },
  { param: 'wbraid', source: 'google', medium: 'cpc' },
  { param: 'gad_source', source: 'google', medium: 'cpc' },
  { param: 'msclkid', source: 'bing', medium: 'cpc' },
  { param: 'fbclid', source: 'facebook', medium: 'cpc' },
  { param: 'ttclid', source: 'tiktok', medium: 'cpc' },
  { param: 'twclid', source: 'twitter', medium: 'cpc' },
  { param: 'li_fat_id', source: 'linkedin', medium: 'cpc' },
  { param: 'ScCid', source: 'snapchat', medium: 'cpc' },
  { param: 'epik', source: 'pinterest', medium: 'cpc' },
];

const REFERRER_MAP = [
  { match: /(^|\.)google\./, source: 'google', medium: 'organic' },
  { match: /(^|\.)bing\./, source: 'bing', medium: 'organic' },
  { match: /(^|\.)yahoo\./, source: 'yahoo', medium: 'organic' },
  { match: /(^|\.)duckduckgo\.com$/, source: 'duckduckgo', medium: 'organic' },
  { match: /(^|\.)baidu\.com$/, source: 'baidu', medium: 'organic' },
  { match: /(^|\.)yandex\./, source: 'yandex', medium: 'organic' },
  { match: /(^|\.)ecosia\.org$/, source: 'ecosia', medium: 'organic' },
  { match: /(^|\.)brave\.com$/, source: 'brave', medium: 'organic' },
  { match: /(^|\.)facebook\.com$|^fb\.com$/, source: 'facebook', medium: 'social' },
  { match: /(^|\.)instagram\.com$/, source: 'instagram', medium: 'social' },
  { match: /(^|\.)linkedin\.com$|^lnkd\.in$/, source: 'linkedin', medium: 'social' },
  { match: /(^|\.)(twitter|x)\.com$|^t\.co$/, source: 'twitter', medium: 'social' },
  { match: /(^|\.)tiktok\.com$/, source: 'tiktok', medium: 'social' },
  { match: /(^|\.)youtube\.com$|^youtu\.be$/, source: 'youtube', medium: 'social' },
  { match: /(^|\.)pinterest\.com$|^pin\.it$/, source: 'pinterest', medium: 'social' },
  { match: /(^|\.)reddit\.com$|^redd\.it$/, source: 'reddit', medium: 'social' },
  { match: /(^|\.)snapchat\.com$/, source: 'snapchat', medium: 'social' },
  { match: /(^|\.)threads\.net$/, source: 'threads', medium: 'social' },
  { match: /(^|\.)whatsapp\.com$|^wa\.me$/, source: 'whatsapp', medium: 'messaging' },
  { match: /(^|\.)telegram\.(org|me)$|^t\.me$/, source: 'telegram', medium: 'messaging' },
  { match: /(^|\.)github\.com$/, source: 'github', medium: 'referral' },
  // Email service providers: medium=email, so reports separate email-driven
  // traffic from organic referrals.
  { match: /(^|\.)list-manage\.com$/, source: 'mailchimp', medium: 'email' },
  { match: /(^|\.)mailchimp\.com$/, source: 'mailchimp', medium: 'email' },
  { match: /(^|\.)mc\.us$/, source: 'mailchimp', medium: 'email' },
  { match: /(^|\.)constantcontact\.com$/, source: 'constantcontact', medium: 'email' },
  { match: /(^|\.)ccsend\.com$/, source: 'constantcontact', medium: 'email' },
  { match: /(^|\.)r20\.rs6\.net$/, source: 'constantcontact', medium: 'email' },
  { match: /(^|\.)mailerlite\.com$/, source: 'mailerlite', medium: 'email' },
  { match: /(^|\.)activecampaign\.com$/, source: 'activecampaign', medium: 'email' },
  { match: /(^|\.)klaviyo\.com$/, source: 'klaviyo', medium: 'email' },
  { match: /(^|\.)hsmsend\.com$/, source: 'hubspot', medium: 'email' },
  { match: /(^|\.)convertkit\.com$/, source: 'convertkit', medium: 'email' },
  { match: /^ck\.email$/, source: 'convertkit', medium: 'email' },
  { match: /(^|\.)substack\.com$/, source: 'substack', medium: 'email' },
  { match: /(^|\.)beehiiv\.com$/, source: 'beehiiv', medium: 'email' },
  { match: /(^|\.)sendgrid\.net$/, source: 'sendgrid', medium: 'email' },
  { match: /(^|\.)mailgun\.org$/, source: 'mailgun', medium: 'email' },
];

function stringValue(params, key) {
  return params && typeof params[key] === 'string' ? params[key] : '';
}

function detectClickId(params) {
  for (const c of CLICK_IDS) {
    const value = stringValue(params, c.param);
    if (value !== '') {
      return { type: c.param, id: value, source: c.source, medium: c.medium };
    }
  }
  return null;
}

/**
 * Source/medium for a referrer. Null means internal navigation (same host).
 * No referrer at all is direct/direct.
 */
function classifyReferrer(referrer, currentHost = '') {
  if (!referrer) return { source: 'direct', medium: 'direct' };

  let host = '';
  try {
    host = new URL(referrer).hostname.toLowerCase();
  } catch {
    host = '';
  }
  if (host === '') return { source: 'unknown', medium: 'referral' };

  const current = String(currentHost || '').toLowerCase();
  if (current !== '' && host === current) return null;

  for (const entry of REFERRER_MAP) {
    if (entry.match.test(host)) {
      return { source: entry.source, medium: entry.medium };
    }
  }
  return { source: host, medium: 'referral' };
}

/**
 * Returns the attribution payload, or {} when nothing should be captured
 * (internal navigation).
 */
function classify(params, referrer = '', currentHost = '') {
  const utmSource = stringValue(params, 'utm_source');
  const utmMedium = stringValue(params, 'utm_medium');
  const clickId = detectClickId(params);

  let source;
  let medium;
  if (utmSource !== '') {
    source = utmSource;
    medium = utmMedium !== '' ? utmMedium : clickId ? clickId.medium : 'unknown';
  } else if (clickId) {
    source = clickId.source;
    medium = clickId.medium;
  } else {
    const ref = classifyReferrer(referrer, currentHost);
    if (ref === null) return {};
    source = ref.source;
    medium = ref.medium;
  }

  const out = { utm_source: source, utm_medium: medium };
  for (const key of ['utm_campaign', 'utm_term', 'utm_content']) {
    const value = stringValue(params, key);
    if (value !== '') out[key] = value;
  }
  if (clickId) {
    out.click_id = clickId.id;
    out.click_id_type = clickId.type;
  }
  return out;
}

function isDirect(touch) {
  return !!touch && touch.utm_source === 'direct' && touch.utm_medium === 'direct' && !touch.click_id;
}

module.exports = { CLICK_IDS, REFERRER_MAP, detectClickId, classifyReferrer, classify, isDirect };
