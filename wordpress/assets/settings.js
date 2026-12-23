// The settings page's one button: "Send one to me now", the report by email.
(() => {
  'use strict';
  const button = document.getElementById('tidesight-send'), out = document.getElementById('tidesight-sent');
  if (!button) return;
  button.addEventListener('click', async () => {
    button.disabled = true;
    out.textContent = '';
    try {
      const r = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'tidesight_tool', do: 'report', _ajax_nonce: button.dataset.nonce }) });
      out.textContent = (await r.json()).said;
    } catch (e) { out.textContent = String(e.message); }
    button.disabled = false;
  });
})();
