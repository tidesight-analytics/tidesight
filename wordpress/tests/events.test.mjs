// What assets/events.js tells the tracker when a shop's scripts say that something was added to the cart.
// node --test wordpress/tests/events.test.mjs
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const CODE = fs.readFileSync(new URL('../assets/events.js', import.meta.url), 'utf8');

/** A page of a shop. nativeFirst: in which order WooCommerce's two ways of saying it arrive. product: the page's own, [id, SKU]. */
function shop({ nativeFirst = false, product } = {}) {
  let now = 1e12, later = [];
  const told = [], native = {}, jquery = {};
  const fire = (on, type, ...args) => (on[type] || []).forEach((f) => f(...args));
  const settle = () => { const l = later; later = []; l.forEach((f) => f()); };
  const heading = (text) => ({ querySelector: () => ({ textContent: text }) });
  const document = { readyState: 'complete', body: {}, addEventListener: (t, f) => (native[t] ||= []).push(f), ...heading('The page') };
  const window = {
    tidesight: (what, name, props) => { if (what === 'track') { const i = (props.items || [])[0]; told.push(i ? i.item_id + ' ' + i.item_name : '?'); } },
    tidesightProduct: product,
    jQuery: () => ({ on: (t, f) => (jquery[t] ||= []).push(f) }),
  };
  vm.runInNewContext(CODE, { window, document, setTimeout: (f) => later.push(f), Date: class extends Date { static now() { return now; } } });
  const button = (classes, id, sku) => {
    const b = { dataset: id ? { product_id: id, product_sku: sku } : {}, matches: () => classes.includes('add_to_cart_button') && !!id };
    b.closest = (s) => (s.includes('button') ? b : heading('Product ' + id));
    return b;
  };
  return {
    told,
    add: (id, sku) => button('add_to_cart_button', id, sku),
    other: (id) => button('remove_from_cart_button', id),
    click: (b) => fire(native, 'click', { target: b }),
    wait: (ms) => { now += ms; },
    answer(b, busy = 0) { // both ways, in one go; busy: how long the page's other scripts take in between
      const ways = [() => fire(jquery, 'added_to_cart', {}, {}, 'hash', b && [b]), () => fire(native, 'wc-blocks_added_to_cart', {})];
      (nativeFirst ? ways.reverse() : ways).forEach((f, i) => { if (i) now += busy; f(); });
      settle();
    },
    block() { fire(native, 'wc-blocks_added_to_cart', {}); settle(); },
    form(id) { // a product's form is sent
      const field = { '[name=add-to-cart]': { value: id }, '[name=quantity]': { value: '1' } };
      fire(native, 'submit', { target: { dataset: {}, matches: () => true, closest: () => heading('Product ' + id), querySelector: (s) => field[s] || null } });
    },
  };
}

for (const nativeFirst of [false, true]) {
  const order = nativeFirst ? ', the browser\'s event first' : '';
  test('two products at once are two' + order, () => {
    const s = shop({ nativeFirst }), a = s.add('11', 'A'), b = s.add('22', '');
    s.click(a); s.wait(300); s.click(b); s.wait(400); s.answer(a); s.wait(300); s.answer(b);
    assert.deepEqual(s.told, ['A Product 11', '22 Product 22']);
  });
  test('a slow phone does not tell it twice' + order, () => {
    const s = shop({ nativeFirst }), a = s.add('11', 'A'), b = s.add('22', 'B');
    s.click(a); s.answer(a, 900); s.wait(200); s.click(b); s.answer(b, 900);
    assert.deepEqual(s.told, ['A Product 11', 'B Product 22']);
  });
  test('the same product twice is two' + order, () => {
    const s = shop({ nativeFirst }), a = s.add('11', 'A');
    s.click(a); s.answer(a); s.wait(900); s.click(a); s.answer(a);
    assert.deepEqual(s.told, ['A Product 11', 'A Product 11']);
  });
  test('a theme that sends the product page\'s form itself tells it once' + order, () => {
    const s = shop({ nativeFirst, product: ['1', 'PAGE'] }), own = s.add('', '');
    s.click(own); s.form('1'); s.wait(4000); s.answer(own);
    const other = s.add('11', 'A');
    s.click(other); s.answer(other);
    assert.deepEqual(s.told, ['PAGE The page', 'A Product 11']);
  });
}

test('a block says nothing of the product: the button clicked knows it', () => {
  const s = shop();
  s.click(s.add('11', 'A')); s.wait(6000); s.block();
  assert.deepEqual(s.told, ['A Product 11']);
});

test('two blocks clicked before the first answer', () => {
  const s = shop();
  s.click(s.add('11', 'A')); s.wait(200); s.click(s.add('22', 'B')); s.wait(300); s.block(); s.wait(200); s.block();
  assert.deepEqual(s.told, ['A Product 11', 'B Product 22']);
});

test('blocks that tell once for several clicks, and never for a product refused', () => {
  const s = shop();
  s.click(s.add('11', 'A')); s.wait(100); s.click(s.add('22', 'B')); s.wait(900); s.block();
  s.wait(5000); s.click(s.add('33', 'C')); s.wait(400); s.block();
  s.wait(5000); s.click(s.add('44', 'D')); // out of stock: nothing is told
  s.wait(20000); s.click(s.add('55', 'E')); s.wait(400); s.block();
  assert.deepEqual(s.told, ['A Product 11', 'B Product 22', 'C Product 33', 'E Product 55']);
});

test('never the product that was just removed from the cart', () => {
  const s = shop();
  s.click(s.add('11', 'A')); s.click(s.other('77')); s.block();
  assert.deepEqual(s.told, ['?']);
});

test('a product seen in a window over another\'s page keeps its own name', () => {
  const s = shop({ product: ['1', 'PAGE'] });
  s.form('555');
  assert.deepEqual(s.told, ['555 Product 555']);
});
