/* LVB Voucher Order Form – vanilla JS. */
(function () {
  'use strict';

  var form = document.getElementById('lvb-voucher-form');
  if (!form) return;

  var cfg = window.lvbVoucher || {};
  var statusEl = form.querySelector('.lvb-vf-status');
  var tiers = form.querySelectorAll('.lvb-vf-tier');
  var customWrap = form.querySelector('.lvb-vf-custom-amount');
  var customInput = form.querySelector('#lvb-vf-custom');

  // Tier selection visual state.
  tiers.forEach(function (tier) {
    tier.addEventListener('click', function () {
      tiers.forEach(function (t) { t.classList.remove('is-selected'); });
      tier.classList.add('is-selected');
      var val = tier.querySelector('input[type="radio"]').value;
      tier.querySelector('input[type="radio"]').checked = true;
      if (val === 'custom') {
        customWrap.hidden = false;
        setTimeout(function () { customInput.focus(); }, 60);
      } else {
        customWrap.hidden = true;
        customInput.value = '';
      }
    });
  });

  function showStatus(message, kind) {
    statusEl.hidden = false;
    statusEl.textContent = message;
    statusEl.classList.remove('is-success', 'is-error');
    statusEl.classList.add(kind === 'success' ? 'is-success' : 'is-error');
    statusEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function validate(formData) {
    var tier = formData.get('tier');
    if (!tier) return 'Bitte wähle einen Betrag.';
    if (tier === 'custom') {
      var amt = parseFloat(formData.get('custom_amount') || '0');
      if (!amt || amt < (cfg.minAmount || 50) || amt > (cfg.maxAmount || 5000)) {
        return 'Betrag muss zwischen CHF ' + (cfg.minAmount || 50) + ' und CHF ' + (cfg.maxAmount || 5000) + ' liegen.';
      }
    }
    if (!(formData.get('from_name') || '').trim()) return 'Bitte Absender ausfüllen.';
    if (!(formData.get('for_name')  || '').trim()) return 'Bitte Empfänger ausfüllen.';
    var email = (formData.get('buyer_email') || '').trim();
    if (!email || email.indexOf('@') < 1) return 'Bitte gültige E-Mail-Adresse angeben.';
    if (!formData.get('consent_privacy')) return 'Bitte Datenschutz bestätigen.';
    if (!formData.get('consent_terms'))   return 'Bitte Gutschein-Bedingungen bestätigen.';
    return null;
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var formData = new FormData(form);
    var err = validate(formData);
    if (err) { showStatus(err, 'error'); return; }

    var submitBtn = form.querySelector('.lvb-vf-submit');
    submitBtn.disabled = true;
    submitBtn.textContent = 'Wird gesendet…';

    formData.append('action', 'lvb_submit_voucher');
    formData.append('nonce', cfg.nonce);

    fetch(cfg.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
      .then(function (res) {
        if (res.ok && res.body && res.body.success) {
          showStatus(res.body.data.message, 'success');
          form.reset();
          tiers.forEach(function (t) { t.classList.remove('is-selected'); });
          customWrap.hidden = true;
          if (window.turnstile) {
            try { window.turnstile.reset(); } catch (e) { /* noop */ }
          }
        } else {
          var m = (res.body && res.body.data && res.body.data.message) || 'Fehler beim Senden. Bitte nochmal versuchen.';
          showStatus(m, 'error');
        }
      })
      .catch(function () {
        showStatus('Netzwerkfehler. Bitte Verbindung prüfen und nochmal versuchen.', 'error');
      })
      .finally(function () {
        submitBtn.disabled = false;
        submitBtn.textContent = 'Gutschein bestellen';
      });
  });
})();
