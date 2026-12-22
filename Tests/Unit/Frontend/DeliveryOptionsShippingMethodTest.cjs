/* global __dirname */
const assert = require('node:assert/strict');
const console = require('node:console');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = path.resolve(__dirname, '../../../view/frontend/web/js/view/delivery-options.js');
const foreign = {available: true, carrier_code: 'flatrate', method_code: 'flatrate'};
const own = {available: true, carrier_code: 'myparcel', method_code: 'myparcel'};

function observable(initial) {
  let value = initial;
  const listeners = [];
  const result = function(next) {
    if (!arguments.length) return value;
    value = next;
    listeners.forEach(listener => listener(next));
  };
  result.subscribe = listener => listeners.push(listener);
  return result;
}


// Small DOM boundary double: attributes/ancestry come from the widget templates below.
// This models selector matching and document capture, not Vue rendering or Leaflet.
function element(markup, parentElement = null) {
  const [, tag, attributes] = /^<([a-z0-9]+)([^>]*)>/i.exec(markup);
  const attrs = Object.fromEntries([...attributes.matchAll(/([\w-]+)(?:="([^"]*)")?/g)]
    .map(([, name, value]) => [name, value ?? '']));
  const node = {tagName: tag, parentElement, attributes: attrs};
  function compound(candidate, selector) {
    const tagMatch = /^[a-z0-9]+/i.exec(selector);
    if (tagMatch && candidate.tagName !== tagMatch[0]) return false;
    if (selector.includes(':checked') && !Object.hasOwn(candidate.attributes, 'checked')) return false;
    const id = /#([\w-]+)/.exec(selector);
    if (id && candidate.attributes.id !== id[1]) return false;
    for (const [, name] of selector.matchAll(/\.([\w-]+)/g)) {
      if (!(candidate.attributes.class || '').split(' ').includes(name)) return false;
    }
    for (const [, name, operator, value] of selector.matchAll(/\[([\w-]+)(?:(\^?=)"([^"]*)")?\]/g)) {
      const actual = candidate.attributes[name];
      if (actual === undefined) return false;
      if (operator === '=' && actual !== value) return false;
      if (operator === '^=' && !actual.startsWith(value)) return false;
    }
    return true;
  }
  node.matches = selector => selector.split(',').some(part => {
    const chain = part.trim().split(/\s+/);
    let candidate = node;
    if (!compound(candidate, chain.pop())) return false;
    while (chain.length) {
      const ancestor = chain.pop();
      do { candidate = candidate.parentElement; } while (candidate && !compound(candidate, ancestor));
      if (!candidate) return false;
    }
    return true;
  });
  node.closest = selector => {
    for (let candidate = node; candidate; candidate = candidate.parentElement) {
      if (candidate.matches(selector)) return candidate;
    }
    return null;
  };
  return node;
}

// myparcelnl/delivery-options@8436f3e474635e42d430680f569a5f60fa0dd05a;
// paths relative to apps/delivery-options/src/:
// views/MyParcelDeliveryOptions/Delivery/DeliveryDateSelector/DateBlock.vue:2-23;
// views/MyParcelDeliveryOptions/Delivery/DeliveryDateSelector/DateSelector.vue:13-40;
// views/MyParcelDeliveryOptions/Pickup/PickupLocationMapMarker/PickupLocationMapMarker.vue:40-46;
// components/map/LeafletMarker/LeafletMarker.vue:58-65;
// components/common/Modal/Modal.vue:2-9;
// views/MyParcelDeliveryOptions/DeliveryOptionsForm/DeliveryOptionsForm.vue:8-13.
function control(kind, inside) {
  const body = element('<body>');
  const root = inside ? element('<div id="myparcel-delivery-options">', body) : body;
  switch (kind) {
    case 'date': {
      const grid = element('<div class="mp-auto-cols-fr mp-flex-grow mp-gap-2 mp-grid mp-grid-flow-col">', root);
      const tile = element('<div role="button" tabindex="0" title="10 December" class="mp-flex mp-flex-col mp-items-center mp-p-3 mp-rounded-xl">', grid);
      return element('<span class="mp-not-sr-only mp-text-3xl">', tile);
    }
    case 'marker':
    case 'popup-marker': {
      const container = kind === 'popup-marker'
        ? element('<div aria-modal="true" data-testid="modal" role="dialog">', body)
        : root;
      const marker = element('<div class="leaflet-marker-icon mp__carrier-marker mp__carrier-marker--postnl" role="button" tabindex="0">', container);
      return element('<span>', marker);
    }
    case 'carrier': return element('<button type="button" data-testid="compact-item-postnl__home">', root);
    case 'back': return element('<button type="button" data-testid="compact-back-button">', root);
    case 'date-next': return element('<button type="button">', root);
    case 'option': return element('<input type="radio" name="deliveryMoment" checked>', root);
    case 'search': return element('<input type="text">', root);
    case 'view-button': return element('<button type="button">', root);
    case 'text': return element('<span>', root);
    default: return root;
  }
}

// Exercise the real AMD module with Magento, DOM and REST boundaries replaced.
function setup(initial = foreign, hasDeliveryOptions = true) {
  const listeners = {};
  const pending = [];
  const debounced = [];
  const storage = [];
  const loader = [];
  const events = [];
  const sentAddresses = [];
  const style = {display: 'block'};
  const hidden = {value: ''};
  const quote = {shippingMethod: observable(initial), shippingAddress: observable({countryId: 'NL'})};
  let module;
  let clicks = 0;
  const checkout = {
    carrierCode: 'myparcel', bestPackageType: 'package',
    configuration: observable({}), hasDeliveryOptions: () => hasDeliveryOptions,
    resolveCountryId: value => value, hideShippingMethods() {},
    rowElement: () => ({click() { clicks++; }}),
    convertDeliveryOptionsToShippingMethod: (options, handlers) => pending.push(handlers),
  };
  const document = {
    querySelector: () => hidden,
    addEventListener(name, handler) { (listeners[name] ||= []).push(handler); },
    body: {dispatchEvent(event) {
      events.push(event.type);
      if (event.type === 'myparcel_update_delivery_options') sentAddresses.push(event.detail.address);
    }},
  };
  vm.runInNewContext(fs.readFileSync(source, 'utf8'), {
    console, document,
    window: {getComputedStyle: () => style, MyParcelConfig: {config: {}, strings: {}}},
    CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
    localStorage: {setItem: (...args) => storage.push(args)},
    define(names, factory) {
      module = factory(
        {debounce: fn => (...args) => debounced.push(() => fn(...args)),
          isEqual: (a, b) => JSON.stringify(a) === JSON.stringify(b)},
        {observable}, method => quote.shippingMethod(method), quote,
        {get: () => observable({})}, checkout, {}, {}, () => ({trigger: event => loader.push(event)})
      );
    },
  }, {filename: source});
  module.setToRenderWhenVisible = () => {};
  module.initialize();
  return {
    module, quote, pending, hidden, storage, loader, events, sentAddresses, style,
    clicks: () => clicks,
    flush: () => { while (debounced.length) debounced.shift()(); },
    update(...args) {
      const detail = args.length ? args[0] : {carrier: 'postnl', deliveryType: 'standard'};
      (listeners.myparcel_updated_delivery_options || []).forEach(handler => handler({detail}));
    },
    interact(type = 'change', inside = true, kind = 'option', key) {
      const controlTarget = control(kind, inside);
      const target = type === 'keydown' ? controlTarget.closest('.mp__carrier-marker') || controlTarget : controlTarget;
      (listeners[type] || []).forEach(handler => handler({target, type, key}));
    },
    respond() { pending.shift().onSuccess([own]); },
  };
}

test('initializes ownership from the restored foreign method before configuration is ready', () => {
  const h = setup(foreign, false);
  assert.equal(h.module.isUsingMyParcelMethod, false);
});

test('passive widget initialization preserves a restored foreign method', () => {
  const h = setup();
  h.update();
  assert.equal(h.pending.length, 0, 'foreign selection must not start a MyParcel conversion');
  assert.equal(h.quote.shippingMethod(), foreign);
  assert.equal(h.hidden.value, '');
  assert.equal(h.events.at(-1), h.module.unselectDeliveryOptionsEvent);
});

test('late widget update preserves a foreign method before debounced callbacks run', () => {
  const h = setup(own);
  h.quote.shippingMethod(foreign);
  h.update();
  assert.equal(h.pending.length, 0);
  assert.equal(h.quote.shippingMethod(), foreign);
});

test('late widget update preserves an observed foreign method', () => {
  const h = setup(own);
  h.quote.shippingMethod(foreign);
  h.flush();
  h.update();
  assert.equal(h.pending.length, 0);
});

test('pending conversion cannot undo a subsequent foreign selection', () => {
  const h = setup(own);
  h.update();
  assert.equal(h.pending.length, 1);
  h.quote.shippingMethod(foreign);
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  assert.equal(h.clicks(), 0);
  assert.equal(h.storage.length, 0);
  assert.equal(h.loader.at(-1), 'processStop');
});

for (const type of ['change', 'click']) {
  test(`explicit widget ${type} allows switching back to MyParcel`, () => {
    const h = setup();
    h.interact(type, true, type === 'click' ? 'marker' : 'option');
    h.update();
    assert.equal(h.pending.length, 1);
    h.respond();
    assert.equal(h.quote.shippingMethod(), own);
    assert.equal(h.storage.length, 1);
  });
}

test('interaction outside the widget does not opt into MyParcel', () => {
  const h = setup();
  h.interact('click', false);
  h.interact('change', false);
  h.update();
  assert.equal(h.pending.length, 0);
});

test('a later foreign selection cancels widget interaction intent', () => {
  const h = setup();
  h.interact();
  h.quote.shippingMethod({...foreign});
  h.update();
  assert.equal(h.pending.length, 0);
});

for (const initial of [null, own]) {
  test(`widget updates still select MyParcel with ${initial ? 'MyParcel restored' : 'no previous selection'}`, () => {
    const h = setup(initial);
    h.update();
    assert.equal(h.pending.length, 1);
    h.respond();
    assert.equal(h.quote.shippingMethod(), own);
    assert.equal(h.clicks(), 1);
  });
}

test('empty widget update does not request a shipping method', () => {
  const h = setup(own);
  h.update({});
  assert.equal(h.pending.length, 0);
});


test('non-selection widget clicks do not authorize a pending response or a passive update', () => {
  const h = setup(own);
  h.update();
  h.quote.shippingMethod(foreign);
  for (const kind of ['blank', 'text', 'view-button']) {
    h.interact('click', true, kind);
    assert.equal(h.module.isUsingMyParcelMethod, false);
  }
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  assert.equal(h.clicks(), 0);
  assert.equal(h.storage.length, 0);
  h.update();
  assert.equal(h.pending.length, 0);
});

test('selection intent does not change ownership before a rate is accepted', () => {
  const h = setup();
  h.interact();
  h.update();
  assert.equal(h.module.isUsingMyParcelMethod, false);
  assert.equal(h.quote.shippingMethod(), foreign);
  h.respond();
  assert.equal(h.module.isUsingMyParcelMethod, true);
});

test('a genuine later selection cannot revive an earlier conversion', () => {
  const h = setup(own);
  h.update();
  h.quote.shippingMethod(foreign);
  h.interact();
  h.update();
  assert.equal(h.pending.length, 2);
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  assert.equal(h.storage.length, 0);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
  assert.equal(h.storage.length, 1);
});

test('changes to non-selection controls do not opt into MyParcel', () => {
  const h = setup();
  h.interact('change', true, 'search');
  h.update();
  assert.equal(h.pending.length, 0);
});

test('choosing a compact carrier allows a new MyParcel conversion', () => {
  const h = setup();
  h.interact('click', true, 'carrier');
  h.update();
  assert.equal(h.pending.length, 1);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

for (const empty of [{}, undefined, null]) {
  test(`empty output (${String(empty)}) clears a previous selection after switching methods`, () => {
    const h = setup(own);
    h.update();
    h.respond();
    assert.equal(JSON.parse(h.hidden.value).carrier, 'postnl');
    h.quote.shippingMethod(foreign);
    h.update(empty);
    assert.equal(h.hidden.value, '{}');
    assert.equal(JSON.stringify(h.module.deliveryOptions), '{}');
    assert.equal(h.pending.length, 0);
    assert.equal(h.quote.shippingMethod(), foreign);
  });
}


test('only the latest delivery-option conversion may select a rate', () => {
  const h = setup(own);
  h.update({carrier: 'postnl', deliveryType: 'standard'});
  h.update({carrier: 'postnl', deliveryType: 'evening'});
  h.respond();
  assert.equal(h.clicks(), 0);
  assert.equal(h.storage.length, 0);
  h.respond();
  assert.equal(h.clicks(), 1);
  assert.equal(h.storage.length, 1);
});

for (const empty of [undefined, null]) {
  test(`empty output (${String(empty)}) does not convert with MyParcel selected`, () => {
    const h = setup(own);
    h.update(empty);
    assert.equal(h.hidden.value, '{}');
    assert.equal(h.pending.length, 0);
  });
}


// DateSelector.vue:30 assigns the date; DeliveryMomentInput.vue:81-119 selects
// a moment programmatically. Only the date tile's click precedes widget output.
test('date-tile click authorizes its programmatically selected delivery moment', () => {
  const h = setup();
  h.interact('click', true, 'date');
  h.update({carrier: 'postnl', deliveryType: 'standard', date: '2026-12-10'});
  assert.equal(h.pending.length, 1);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

test('date-navigation buttons and date-shaped controls outside the widget do not opt in', () => {
  const h = setup();
  h.interact('click', true, 'date-next');
  h.interact('click', false, 'date');
  h.update();
  assert.equal(h.pending.length, 0);
});

// DeliveryOptionsForm.vue:99-104 clears selection on compact-back-button.
// useDeliveryOptionsOutgoingEvents.ts:12-19 emits the resulting undefined value.
for (const empty of [{}, undefined, null]) {
  test(`back-to-overview and empty output (${String(empty)}) invalidate a pending conversion`, () => {
    const h = setup();
    h.interact('click', true, 'carrier');
    h.update();
    assert.equal(h.pending.length, 1);
    h.interact('click', true, 'back');
    h.update(empty);
    h.respond();
    assert.equal(h.quote.shippingMethod(), foreign);
    assert.equal(h.clicks(), 0);
    assert.equal(h.storage.length, 0);
    assert.equal(h.hidden.value, '{}');
    h.update();
    assert.equal(h.pending.length, 0, 'cleared intent must not authorize later passive output');
  });
}

// useResolvedValues.ts:135-142 also emits undefined during request loading,
// so a fresh customer choice must survive that gap without reviving an old request.
test('loading output preserves a fresh choice until its first resolved output', () => {
  const h = setup();
  h.interact('click', true, 'date');
  h.update(undefined);
  h.update({carrier: 'postnl', deliveryType: 'standard', date: '2026-12-10'});
  assert.equal(h.pending.length, 1);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

test('cleared resolved output invalidates a request without needing a back-button click', () => {
  const h = setup();
  h.interact();
  h.update();
  h.quote.shippingMethod(foreign);
  h.update(undefined);
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  h.update();
  assert.equal(h.pending.length, 0);
});

test('a new choice after clearing can resolve without reviving the old response', () => {
  const h = setup();
  h.interact('click', true, 'carrier');
  h.update();
  h.interact('click', true, 'back');
  h.update(undefined);
  h.interact('click', true, 'carrier');
  h.update(undefined);
  h.update();
  assert.equal(h.pending.length, 2);
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

// LeafletMarker.vue:59-65 invokes onMarkerClick for exactly Enter and Space.
for (const key of ['Enter', 'Space']) {
  test(`inline pickup marker keydown ${key} authorizes pickup output`, () => {
    const h = setup();
    h.interact('keydown', true, 'marker', key);
    h.update({carrier: 'postnl', deliveryType: 'pickup', pickupLocation: {locationCode: '123'}});
    assert.equal(h.pending.length, 1);
    h.respond();
    assert.equal(h.quote.shippingMethod(), own);
  });
}

// Modal.vue:2-9 teleports the map outside #myparcel-delivery-options.
for (const [type, key] of [['click', undefined], ['keydown', 'Enter'], ['keydown', 'Space']]) {
  test(`teleported pickup marker ${type} ${key || ''} authorizes pickup output`, () => {
    const h = setup();
    h.interact(type, false, 'popup-marker', key);
    h.update({carrier: 'postnl', deliveryType: 'pickup', pickupLocation: {locationCode: '123'}});
    assert.equal(h.pending.length, 1);
    h.respond();
    assert.equal(h.quote.shippingMethod(), own);
  });
}

test('unrelated markers outside the widget and non-activation keys do not opt in', () => {
  const h = setup();
  h.interact('click', false, 'marker');
  h.interact('keydown', true, 'marker', 'Escape');
  h.interact('keydown', false, 'popup-marker', 'ArrowDown');
  h.update();
  assert.equal(h.pending.length, 0);
});

// A carrier click with no output followed by the real reset control must not
// leave permission for the next passive update.
test('back-to-overview cancels selection intent even when the choice produced no output', () => {
  const h = setup();
  h.interact('click', true, 'carrier');
  h.interact('click', true, 'back');
  h.update();
  assert.equal(h.pending.length, 0);
});


test('loading output from a compact carrier choice may precede its first resolved selection', () => {
  const h = setup();
  h.interact('click', true, 'carrier');
  h.update(undefined);
  h.update();
  assert.equal(h.pending.length, 1);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});


// useResolvedValues.ts:135-142 can become unresolved after an earlier output too;
// checkout.js:123-134 refreshes widget configuration when the subtotal changes.
test('loading after a first output retains the date choice and rejects the obsolete response', () => {
  const h = setup();
  h.interact('click', true, 'date');
  h.update();
  h.update(undefined);
  h.update();
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign, 'the obsolete pre-loading rate must not be selected');
  assert.equal(h.pending.length, 1, 'recovered output must have started a replacement conversion');
  assert.equal(h.module._hasMyParcelSelection, true);
  assert.equal(JSON.parse(h.hidden.value).carrier, 'postnl');
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

test('a stale response arriving during loading cannot revoke the retained explicit choice', () => {
  const h = setup();
  h.interact('click', true, 'date');
  h.update();
  h.update(undefined);
  h.respond();
  assert.equal(h.quote.shippingMethod(), foreign);
  assert.equal(h.clicks(), 0);
  h.update();
  assert.equal(h.pending.length, 1);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

test('losing all rates does not hand a foreign selection over to MyParcel', () => {
  const h = setup();
  h.quote.shippingMethod(null);
  assert.equal(h.module.isUsingMyParcelMethod, false);
  h.update();
  assert.equal(h.pending.length, 0);
});

test('losing all rates keeps the choice the customer made in the widget', () => {
  const h = setup();
  h.interact('click', true, 'date');
  h.update();
  h.quote.shippingMethod(null);
  h.respond();
  assert.equal(h.quote.shippingMethod(), own);
});

test('an address changed during a foreign selection is sent once when MyParcel is selected', () => {
  const h = setup();
  h.quote.shippingAddress({countryId: 'NL', postcode: '2132JE'});
  h.flush();
  assert.equal(h.sentAddresses.length, 0);
  h.quote.shippingMethod(own);
  h.quote.shippingMethod({...own});
  assert.deepEqual(h.sentAddresses.map(address => address.postalCode), ['2132JE']);
});

test('selecting MyParcel does not resend an unchanged address', () => {
  const h = setup();
  h.quote.shippingMethod(own);
  h.flush();
  assert.equal(h.sentAddresses.length, 0);
});

test('only empty output is processed while the shipping step is hidden', () => {
  const h = setup(own);
  h.update();
  assert.equal(h.pending.length, 1);
  h.style.display = 'none';
  h.update({carrier: 'dhl', deliveryType: 'standard'});
  assert.equal(h.pending.length, 1);
  assert.equal(JSON.parse(h.hidden.value).carrier, 'postnl');
  h.update({});
  assert.equal(h.hidden.value, '{}');
  h.respond();
  assert.equal(h.clicks(), 0, 'empty output cancels the pending conversion');
});
