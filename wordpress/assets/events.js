// Things a visitor does that only the page hears: a message sent with a form plugin that does not leave the page, a product
// added to WooCommerce's cart. They become events (docs/tracker.md), named as GA4 names them.
((w, d) => {
  'use strict';
  const track = (name, props, value) => { try { if (typeof w.tidesight === 'function') w.tidesight('track', name, props, value); } catch (e) { /* never in the way */ } };
  let last = '', at = 0;
  const lead = (by, form) => { // some plugins tell twice
    const key = by + form;
    if (key === last && Date.now() - at < 3000) return;
    last = key; at = Date.now();
    track('generate_lead', { form: String(form || ''), form_plugin: by });
  };
  d.addEventListener('wpcf7mailsent', (e) => { const x = e.detail || {}; lead('contact-form-7', x.contactFormId || x.unitTag); });
  d.addEventListener('wpformsAjaxSubmitSuccess', (e) => lead('wpforms', e.target && e.target.dataset && e.target.dataset.formid));
  d.addEventListener('gform_confirmation_loaded', (e) => lead('gravity-forms', e.detail && e.detail.formId));
  d.addEventListener('nfFormSubmitResponse', (e) => lead('ninja-forms', e.detail && e.detail.response && e.detail.response.data && e.detail.response.data.form_id));
  d.addEventListener('forminator:form:submit:success', (e) => lead('forminator', e.detail && e.detail.form_id));
  d.addEventListener('wc-blocks_added_to_cart', () => track('add_to_cart', {}));
  const product = (x) => ({ items: [{ item_id: String(x.id || ''), item_name: String(x.name || ''), quantity: +x.quantity || 1 }] });
  const jq = () => {
    const $ = w.jQuery;
    if (!$) return;
    $(d).on('gform_confirmation_loaded', (e, id) => lead('gravity-forms', id));
    $(d).on('wpformsAjaxSubmitSuccess', (e) => lead('wpforms', e.target && e.target.dataset && e.target.dataset.formid));
    $(d).on('submit_success', (e) => { const f = $(e.target); if (f.is('.elementor-form')) lead('elementor', f.attr('name') || f.find('[name=form_id]').val()); });
    $(d).on('fluentform_submission_success', (e, x) => lead('fluent-forms', x && x.form && x.form.attr && x.form.attr('data-form_id')));
    $(d).on('frmFormComplete', (e, form) => lead('formidable', form && $(form).find('[name=form_id]').val()));
    $(d).on('nfFormSubmitResponse', (e, x) => lead('ninja-forms', x && x.id));
    $(d).on('forminator:form:submit:success', (e) => lead('forminator', $(e.target).attr('data-form-id')));
    $(d.body).on('added_to_cart', (e, fragments, hash, button) => {
      const b = button && button[0];
      if (b) track('add_to_cart', product({ id: b.dataset.product_id, name: b.dataset.product_name || b.getAttribute('aria-label') || '', quantity: b.dataset.quantity }));
    });
  };
  d.addEventListener('submit', (e) => { // a product's own page: the form leaves for the cart
    const f = e.target;
    if (!f || !f.matches || !f.matches('form.cart')) return;
    const b = f.querySelector('[name=add-to-cart]'), q = f.querySelector('[name=quantity]'), v = f.querySelector('[name=variation_id]'), h = d.querySelector('.product_title, h1');
    track('add_to_cart', product({ id: (v && +v.value) || (b && b.value), name: h && h.textContent.trim(), quantity: q && q.value }));
    try { w.tidesight('flush'); } catch (x) { /* never in the way */ }
  }, true);
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', jq); else jq();
})(window, document);
