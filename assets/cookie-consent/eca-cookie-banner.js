/**
 * Apex SEO Cookie Consent Banner
 * UK GDPR/PECR-compliant cookie consent manager.
 * Vanilla JS — no dependencies.
 */
(function () {
  'use strict';

  var CONFIG = window.ecaCookieConfig || {};
  var COOKIE_NAME = CONFIG.cookieName || 'eca_cookie_consent';
  var POLICY_VER = CONFIG.policyVersion || '1.0';
  var EXPIRY_DAYS = CONFIG.expiryDays || 365;
  var REPROMPT_DAYS = CONFIG.repromptDays || 180;
  var LOG_ENDPOINT = CONFIG.logEndpoint || '';
  var LOG_ENABLED = CONFIG.logEnabled || false;
  var CATEGORIES = CONFIG.categories || [];
  var SNIPPETS = CONFIG.snippets || [];

  // ── DOM refs ──
  var gate = null;
  var banner = null;
  var prefsModal = null;
  var manageBtn = null;

  // ── State ──
  var currentConsent = null;

  // ── Cookie helpers ──
  function setCookie(name, value, days) {
    var d = new Date();
    d.setTime(d.getTime() + days * 86400000);
    var secure = location.protocol === 'https:' ? ';Secure' : '';
    document.cookie =
      name +
      '=' +
      encodeURIComponent(value) +
      ';path=/;SameSite=Lax;expires=' +
      d.toUTCString() +
      secure;
  }

  function getCookie(name) {
    var match = document.cookie.split(';').find(function (c) {
      return c.trim().indexOf(name + '=') === 0;
    });
    if (!match) return null;
    try {
      return JSON.parse(decodeURIComponent(match.trim().substring(name.length + 1)));
    } catch (e) {
      return null;
    }
  }

  function deleteCookie(name) {
    document.cookie = name + '=;path=/;expires=Thu, 01 Jan 1970 00:00:00 GMT';
  }

  // ── Visitor hash (anonymous, session-stable) ──
  function getVisitorHash() {
    var stored = sessionStorage.getItem('eca_vh');
    if (stored) return stored;
    var arr = new Uint8Array(16);
    crypto.getRandomValues(arr);
    var hash = Array.from(arr, function (b) {
      return b.toString(16).padStart(2, '0');
    }).join('');
    sessionStorage.setItem('eca_vh', hash);
    return hash;
  }

  // ── Consent storage ──
  function readConsent() {
    var data = getCookie(COOKIE_NAME);
    if (!data) return null;

    // Version mismatch — re-prompt
    if (data.v !== POLICY_VER) return null;

    // Re-prompt after configured days
    if (data.t) {
      var age = (Date.now() / 1000 - data.t) / 86400;
      if (age > REPROMPT_DAYS) return null;
    }

    return data;
  }

  function saveConsent(categories, action) {
    var data = {
      v: POLICY_VER,
      t: Math.floor(Date.now() / 1000),
      c: categories,
    };

    setCookie(COOKIE_NAME, JSON.stringify(data), EXPIRY_DAYS);
    currentConsent = data;

    // Log to server
    if (LOG_ENABLED && LOG_ENDPOINT) {
      try {
        fetch(LOG_ENDPOINT, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            consent: categories,
            action: action,
            policy_version: POLICY_VER,
            visitor_hash: getVisitorHash(),
          }),
        }).catch(function () {});
      } catch (e) {}
    }

    // Dispatch custom event
    document.dispatchEvent(
      new CustomEvent('eca:consent-updated', {
        detail: { categories: categories, action: action },
      })
    );
  }

  // ── Script activation ──
  function activateBlockedScripts(category) {
    var blocked = document.querySelectorAll(
      'script[type="text/eca-blocked"][data-eca-category="' + category + '"]'
    );
    blocked.forEach(function (old) {
      var el = document.createElement('script');
      if (old.src) el.src = old.src;
      if (old.textContent) el.textContent = old.textContent;
      // Copy attributes except type and data-eca-category
      Array.from(old.attributes).forEach(function (attr) {
        if (attr.name !== 'type' && attr.name !== 'data-eca-category') {
          el.setAttribute(attr.name, attr.value);
        }
      });
      old.parentNode.replaceChild(el, old);
    });
  }

  function injectSnippet(snippet) {
    var el = document.createElement('script');
    el.textContent = snippet;
    document.body.appendChild(el);
  }

  function fireScripts(categories) {
    for (var cat in categories) {
      if (categories[cat] && cat !== 'essential') {
        activateBlockedScripts(cat);
      }
    }
    // Inject configured inline snippets
    SNIPPETS.forEach(function (s) {
      if (categories[s.category]) {
        injectSnippet(s.snippet);
      }
    });
  }

  // ── Build category map ──
  function buildAllTrue() {
    var map = {};
    CATEGORIES.forEach(function (c) {
      map[c.slug] = true;
    });
    return map;
  }

  function buildAllFalseExceptRequired() {
    var map = {};
    CATEGORIES.forEach(function (c) {
      map[c.slug] = !!c.required;
    });
    return map;
  }

  function buildFromCheckboxes() {
    var map = {};
    CATEGORIES.forEach(function (c) {
      if (c.required) {
        map[c.slug] = true;
      } else {
        var cb = prefsModal.querySelector(
          '.eca-cp__toggle[data-category="' + c.slug + '"]'
        );
        map[c.slug] = cb ? cb.checked : false;
      }
    });
    return map;
  }

  // ── UI ──
  function showBanner() {
    if (gate) {
      gate.style.display = '';
      gate.removeAttribute('aria-hidden');
    }
    document.body.classList.add('eca-consent-pending');
    trapFocus(banner);
  }

  function hideBanner() {
    if (gate) {
      gate.style.display = 'none';
      gate.setAttribute('aria-hidden', 'true');
    }
    document.body.classList.remove('eca-consent-pending');
  }

  function showManageBtn() {
    if (manageBtn) manageBtn.style.display = '';
  }

  function hideManageBtn() {
    if (manageBtn) manageBtn.style.display = 'none';
  }

  function showPrefs() {
    if (!prefsModal) return;
    // Set checkbox states from current consent
    CATEGORIES.forEach(function (c) {
      if (c.required) return;
      var cb = prefsModal.querySelector(
        '.eca-cp__toggle[data-category="' + c.slug + '"]'
      );
      if (cb) {
        cb.checked = currentConsent && currentConsent.c ? !!currentConsent.c[c.slug] : false;
      }
    });
    prefsModal.style.display = '';
    trapFocus(prefsModal);
  }

  function hidePrefs() {
    if (prefsModal) prefsModal.style.display = 'none';
  }

  // ── Focus trap for accessibility ──
  function trapFocus(el) {
    if (!el) return;
    var focusable = el.querySelectorAll(
      'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
    );
    if (focusable.length) focusable[0].focus();
  }

  // ── Actions ──
  function acceptAll() {
    var cats = buildAllTrue();
    saveConsent(cats, 'accept_all');
    fireScripts(cats);
    hideBanner();
    hidePrefs();
    showManageBtn();
  }

  function rejectAll() {
    var cats = buildAllFalseExceptRequired();
    saveConsent(cats, 'reject_all');
    hideBanner();
    hidePrefs();
    showManageBtn();
  }

  function savePreferences() {
    var cats = buildFromCheckboxes();
    saveConsent(cats, 'save_preferences');
    fireScripts(cats);
    hideBanner();
    hidePrefs();
    showManageBtn();
  }

  // ── Event binding ──
  function bindActions() {
    document.addEventListener('click', function (e) {
      var target = e.target.closest('[data-eca-action]');
      if (!target) return;

      var action = target.getAttribute('data-eca-action');
      switch (action) {
        case 'accept-all':
          acceptAll();
          break;
        case 'reject-all':
          rejectAll();
          break;
        case 'manage':
          hideBanner();
          showPrefs();
          break;
        case 'save-prefs':
          savePreferences();
          break;
        case 'close-prefs':
          hidePrefs();
          if (!currentConsent) showBanner();
          break;
        case 'reopen':
          hideManageBtn();
          showPrefs();
          break;
      }
    });

    // Escape key: only closes preferences when there is already saved consent.
    // When no consent exists the gate must stay open until the user chooses.
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        if (prefsModal && prefsModal.style.display !== 'none') {
          if (currentConsent) {
            hidePrefs();
          }
          // else: no consent yet — keep prefs open, user must choose
        }
      }
    });
  }

  // ── Init ──
  function init() {
    gate = document.getElementById('eca-consent-gate');
    banner = document.getElementById('eca-cookie-banner');
    prefsModal = document.getElementById('eca-cookie-prefs');
    manageBtn = document.getElementById('eca-cookie-manage');

    if (!banner) return;

    bindActions();

    currentConsent = readConsent();

    if (currentConsent) {
      // Valid consent exists — activate scripts and show manage button
      fireScripts(currentConsent.c);
      showManageBtn();
    } else {
      // No valid consent — show banner, block everything
      showBanner();
    }
  }

  // Run on DOMContentLoaded or immediately if already loaded
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
