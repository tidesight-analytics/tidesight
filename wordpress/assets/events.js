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

  // WooCommerce: its scripts say that something was added, in jQuery's way, in the browser's, or in both at once. The blocks do
  // not say what: the button just clicked knows. Items are named as at the checkout (includes/Shop.php), by their SKU if they
  // have one.
  let buttons = [], sent = false, heard = [], ahead = 0;
  const text = (e) => (e ? e.textContent.trim() : '');
  const add = (id, name, quantity) => track('add_to_cart', id ? { items: [{ item_id: String(id), item_name: name, quantity: +quantity || 1 }] } : {});
  const listed = (b) => { // a button in a list of products
    if (!b || !b.dataset.product_id) {
      if (!sent) add('', '', 1);
      sent = false; // a product's form, which the theme sent without leaving the page: told when it was sent
      return;
    }
    const card = b.closest('li, .product, .wc-block-grid__product');
    add(b.dataset.product_sku || b.dataset.product_id, text(card && card.querySelector('.woocommerce-loop-product__title, .wp-block-post-title, .wc-block-grid__product-title, h2, h3')), b.dataset.quantity);
  };
  d.addEventListener('click', (e) => {
    const b = e.target && e.target.closest && e.target.closest('a, button, input, [role=button]');
    if (!b) return;
    ahead = 0;
    if (!b.matches('.add_to_cart_button[data-product_id]')) { buttons = []; return; } // a cart's "remove" has a product too
    b.at = Date.now();
    buttons.push(b);
  }, true);
  d.addEventListener('wc-blocks_added_to_cart', () => {
    const at = Date.now();
    setTimeout(() => { // each of jQuery's, before this one or just after it, makes one of these: told already
      heard = heard.filter((t) => t > at - 3000);
      if (heard.length) { heard.shift(); return; }
      // The blocks tell once for all that was clicked while the shop was answering; older ones, once for each.
      const all = buttons.filter((b) => b.at > at - 10000);
      buttons = [];
      if (all.length) { all.forEach(listed); ahead = all.length - 1; } else if (ahead) ahead--; else listed();
    });
  });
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
    $(d.body).on('added_to_cart', (e, fragments, hash, b) => { if (!b || !b[0]) return; heard.push(Date.now()); buttons = buttons.filter((x) => x !== b[0]); listed(b[0]); });
  };
  d.addEventListener('submit', (e) => { // a product's own page: the form leaves for the cart
    const f = e.target;
    if (!f || !f.matches || !f.matches('form.cart')) return;
    const b = f.querySelector('[name=add-to-cart]'), q = f.querySelector('[name=quantity]'), v = f.querySelector('[name=variation_id]');
    const page = w.tidesightProduct || [], own = !b || !b.value || b.value === page[0], box = own ? null : f.closest('.product'); // else another's, seen in a window
    let id = (own && page[1]) || (b && b.value) || '';
    if (v && +v.value) {
      id = v.value;
      try { id = JSON.parse(f.dataset.product_variations).find((x) => x.variation_id === +v.value).sku || id; } catch (x) { /* many of them: not in the page */ }
    }
    add(id, text((box || d).querySelector('.product_title, h1')), q && q.value);
    sent = true;
    try { w.tidesight('flush'); } catch (x) { /* never in the way */ }
  }, true);
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', jq); else jq();
})(window, document);
