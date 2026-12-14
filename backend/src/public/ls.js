/**
 * LeadStream standalone script. Installs on any site with one tag, no
 * WordPress needed:
 *
 *   <script async src="https://relay.example.com/ls.js" data-site="SITE_KEY"></script>
 *
 * Built from plugin/assets/js/capture.js. The difference: this script holds
 * no source logic. It sends the page URL and referrer to the backend, which
 * classifies the visit, records the touch and sets the cookies. The script
 * then fills hidden form fields from those cookies, the way the plugin does.
 *
 * Optional attributes:
 *   data-debug         log to the console
 *   data-inject="off"  only fill hidden fields that already exist; do not add
 *                      new ones to forms
 *
 * For a site's own form code:
 *   window.leadstream.ready        Promise, settles once the visit is recorded
 *   window.leadstream.visitorId()  the visitor ID, or '' if there is none
 */
(function () {
	'use strict';

	var script  = document.currentScript || document.querySelector('script[data-site][src*="ls.js"]');
	var siteKey = script && script.getAttribute('data-site');
	if (!siteKey || window.leadstream) return;

	// The backend lives wherever this file was served from, so the same script
	// works on a relay subdomain and behind a same-origin rewrite such as /ls/.
	var BASE        = script.src.replace(/\/ls\.js(\?.*)?$/, '');
	var DEBUG       = script.hasAttribute('data-debug');
	var INJECT      = script.getAttribute('data-inject') !== 'off';
	var PREFIX      = 'leadstream_';
	var STORAGE_KEY = 'leadstream_captured';
	var visitorId   = '';

	function log() {
		if (!DEBUG) return;
		try { console.log.apply(console, ['[leadstream]'].concat([].slice.call(arguments))); } catch (e) {}
	}

	function getCookie(name) {
		var m = document.cookie.match(new RegExp('(?:^|; )' + PREFIX + name + '=([^;]*)'));
		if (!m) return '';
		try { return decodeURIComponent(m[1]); } catch (e) { return ''; }
	}

	function currentVisitorId() {
		return getCookie('visitor') || visitorId;
	}

	function capture() {
		// Per-URL session dedup. The same URL refreshed in the same tab is not a
		// new touch. A different URL or query string is sent, and the backend
		// decides whether it is one.
		var pageKey = STORAGE_KEY + ':' + location.pathname + location.search;
		try {
			if (sessionStorage.getItem(pageKey) === '1') {
				log('already sent this URL in this session');
				return Promise.resolve();
			}
		} catch (e) { /* sessionStorage disabled; proceed */ }

		if (typeof window.fetch !== 'function') return Promise.resolve();

		// Browsers driven by automation (test tools, scrapers) are not visitors.
		if (navigator.webdriver) return Promise.resolve();

		return fetch(BASE + '/v1/collect', {
			method: 'POST',
			credentials: 'include',
			keepalive: true,
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				site_key: siteKey,
				url: location.href,
				referrer: document.referrer || ''
			})
		}).then(function (response) {
			if (!response.ok) throw new Error('collect returned ' + response.status);
			try { sessionStorage.setItem(pageKey, '1'); } catch (e) {}
			return response.json();
		}).then(function (data) {
			// Kept in memory too, for browsers that refuse the cookie.
			if (data && data.visitor_id) visitorId = data.visitor_id;
			log('visit recorded', data);
		}).catch(function (err) {
			// No client-side fallback on purpose: a guessed source is worse than
			// a missing one.
			log('collect failed', err);
		});
	}

	var FIELD_KEYS = [
		'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
		'click_id', 'click_id_type', 'first_page', 'referrer'
	];

	// Platform-native click-ID field names. Kept in sync with CLICK_IDS in
	// backend/src/lib/classifier.js.
	var CLICK_ID_ALIASES = [
		'gclid', 'dclid', 'gbraid', 'wbraid', 'gad_source',
		'msclkid', 'fbclid', 'ttclid', 'twclid', 'li_fat_id',
		'ScCid', 'epik'
	];

	var VISITOR_FIELD = PREFIX + 'visitor';

	function valueFor(key) {
		if (key === VISITOR_FIELD) return currentVisitorId();
		var value = getCookie(key);
		return key === 'first_page' && !value ? location.href : value;
	}

	// The longest key found in the field name wins, so a field named
	// ls_click_id_type is never filled with the click ID itself.
	function keyFor(name) {
		if (name.indexOf(VISITOR_FIELD) !== -1) return VISITOR_FIELD;
		var best = '';
		for (var i = 0; i < FIELD_KEYS.length; i++) {
			if (name.indexOf(FIELD_KEYS[i]) !== -1 && FIELD_KEYS[i].length > best.length) best = FIELD_KEYS[i];
		}
		return best;
	}

	// Only hidden inputs are ever written, so a visible field a visitor types
	// into (say, "referrer name") is never touched.
	function fillForm(form) {
		var clickIdValue = getCookie('click_id');
		var clickIdType  = getCookie('click_id_type');
		var fields       = form.querySelectorAll('input[type="hidden"][name]');
		for (var i = 0; i < fields.length; i++) {
			var field = fields[i];
			if (field.getAttribute('data-leadstream-injected')) continue;
			var name = field.name;
			// A field named for a click-ID type (gclid, or form_fields[gclid])
			// is filled only when the stored click ID is of that type.
			var alias = name.replace(/^.*\[([^\]]+)\]$/, '$1');
			if (CLICK_ID_ALIASES.indexOf(alias) !== -1) {
				field.value = clickIdValue && clickIdType === alias ? clickIdValue : '';
				log('filled alias', name, '=', field.value);
				continue;
			}
			var key = keyFor(name);
			if (!key) continue;
			field.value = valueFor(key);
			log('filled', name, '=', field.value);
		}
	}

	// Universal injection: add attribution as hidden inputs to POST forms that
	// do not have the fields. Skipped for GET forms (search) and for forms with
	// a password field (sign-in, sign-up, payment).
	var INJECT_KEYS = [
		'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
		'click_id', 'first_page', 'referrer'
	];

	function shouldInject(form) {
		if (!INJECT) return false;
		if ((form.getAttribute('method') || 'get').toLowerCase() === 'get') return false;
		return !form.querySelector('input[type="password"]');
	}

	function ensureHiddenInput(form, name, value) {
		var existing = form.querySelector('input[name="' + name + '"], input[name$="[' + name + ']"]');
		if (existing) {
			if (existing.getAttribute('data-leadstream-injected')) existing.value = value;
			return;
		}
		if (!value) return;
		var input = document.createElement('input');
		input.type  = 'hidden';
		input.name  = name;
		input.value = value;
		input.setAttribute('data-leadstream-injected', '1');
		form.appendChild(input);
	}

	function injectAttribution(form) {
		if (!shouldInject(form)) return;
		for (var i = 0; i < INJECT_KEYS.length; i++) {
			ensureHiddenInput(form, INJECT_KEYS[i], valueFor(INJECT_KEYS[i]));
		}
		var clickIdValue = getCookie('click_id');
		var clickIdType  = getCookie('click_id_type');
		if (clickIdValue && CLICK_ID_ALIASES.indexOf(clickIdType) !== -1) {
			ensureHiddenInput(form, clickIdType, clickIdValue);
		}
	}

	function processForm(form) {
		if (!form || typeof form.querySelectorAll !== 'function') return;
		fillForm(form);
		injectAttribution(form);
	}

	function processForms() {
		var forms = document.querySelectorAll('form');
		for (var i = 0; i < forms.length; i++) processForm(forms[i]);
	}

	// Forms added later: popups, lazy sections, and client-side page changes in
	// single-page apps.
	function watchForNewForms() {
		if (typeof window.MutationObserver !== 'function') return;
		new MutationObserver(function (mutations) {
			for (var i = 0; i < mutations.length; i++) {
				var added = mutations[i].addedNodes;
				for (var j = 0; j < added.length; j++) {
					var node = added[j];
					if (!node || node.nodeType !== 1) continue;
					if (node.tagName === 'FORM') {
						processForm(node);
					} else if (typeof node.querySelectorAll === 'function') {
						var nested = node.querySelectorAll('form');
						for (var k = 0; k < nested.length; k++) processForm(nested[k]);
					}
				}
			}
		}).observe(document.body, { childList: true, subtree: true });
	}

	function onReady(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	// Forms are processed after the visit is recorded, so the cookies the
	// backend sets are in place before they are read.
	var ready = capture();

	window.leadstream = {
		ready: ready,
		visitorId: currentVisitorId
	};

	onReady(function () {
		ready.then(function () {
			processForms();
			watchForNewForms();
		});
	});
})();
