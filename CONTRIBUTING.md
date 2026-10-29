# Contributing

## Adding a shipment option

A `toggle` option needs its snake_case key in `RefShipmentShipmentOptions::setters()`:
`OrderExportOptions` throws a `LogicException` without one. The form and the export take only an
option that `ShipmentOption::isSendable()` accepts: a yes/no field of the SDK shipment model that the
SDK maps (not `tracked`), or an amount that the export fills itself (insurance). An option
with only a label, such as `extra_assurance`, needs such a field. If the SDK does not know the
option, update the SDK first. The key in the request body comes from `ShipmentOptionMapper`; the
module keeps no alias.

An option that capabilities offer needs no code. `CapabilitySet::optionsFor()` derives its module
name from the capabilities response key (`noTracking` becomes `no_tracking`). The shipment options
modal renders it under a label read from that name and stores it on the order.
`ShipmentOptionsResolver::resolve()` decides it, and `OrderExportOptions` sends it when the SDK has a
setter. Combination rules come from
the capabilities `requires` and `excludes`, which `resolve()` applies. At export, the module leaves
off an option that capabilities do not offer for the shipment. The settings form adds an
`Automate '<label>'` toggle for it, or `<label>` and `<label> fee` for a mailbox option.

The option's label and each settings form text is a msgid with a row in every locale file in `i18n/`
except `en_US.csv`. The form builds some msgids from the label, so a new label needs a row for each of
them; the facts below say which. `SettingsFormTranslationsTest` fails when an option in
`ShipmentOption::DEFINITIONS` lacks a row.

Add code only for what capabilities cannot say.

### A row in `ShipmentOption::DEFINITIONS`

Everything the module knows about an option is one row in `ShipmentOption::DEFINITIONS`. Set only
the facts the option needs. The docblocks of `ShipmentOption::FLAGS` and `ShipmentOption::TEXTS` say
what each fact does.

- **A label of its own:** `label`, and its translation in `i18n/`. Without one, the label is the
  name with spaces and a capital (`no_tracking` is "No tracking"), translated through `i18n/`. The shipping method title shows the label when the option is on.
  `settingsLabel` and `tooltip` give the settings form its own label and tooltip. Each one is a
  msgid. Where the settings form builds a msgid from `<label>`, it uses `settingsLabel` when that is
  set.
- **A fee or a from-price:** `checkout` for an option with a checkout fee, `fromPrice` (and
  `fromPriceTooltip`) for one that the settings automate above an order total. The rate adds the fee
  from `delivery/<name>_fee`, and the checkout widget shows it as `price<Name>` (`only_recipient` is
  `priceOnlyRecipient`). `checkout` adds the msgids `<label>` and `<label> fee` to the delivery
  group, and `fromPriceTooltip` adds `'<label>' operates above a certain order total amount`.
- **A mailbox option:** `mailbox`. Its settings then go in the mailbox group, not in the default
  options group, and its fee is `mailbox/<name>_fee`. It adds the msgids `<label>` and
  `<label> fee` to the mailbox group.
- **A place in the fail-open form:** `toggle`. The New Shipment form shows these options when
  capabilities could not be read. Each toggle is also a key stored on every order.
  `Tests/Unit/Model/Shipment/ShipmentOptionParityTest.php` fails when a toggle does not reach the
  shipment that the API receives.

The row order is the order of every option list: the REST v1 `shipmentOptions` and the New Shipment
form.

### An option that an order must keep

Add it to `ShipmentOption::LIMIT_CHECKOUT_OPTIONS`, as for the age check of an 18+ order. The checkout
then sends the option in its capabilities lookup, and does not offer a carrier, package type or
delivery type that cannot carry it. A default such as signature must not be one: the PostNL mailbox
excludes it, so mailbox would disappear for every cart.

### An option in the checkout

`checkout` adds the settings fields, the fee in the rate and the price in the widget. The checkout
widget must support the option, and `Service\CheckoutCarrierSettings::getCarrierSettings()` must
switch it on: add its `allow<Name>` key, from `hasOption()` and `delivery/<name>_active`, as
`signature` does. `Service\CheckoutChoiceGuard` reads that key at Place order and leaves out an
option that has none.

### A rule that capabilities do not give

Add a method on `ShipmentOptionsResolver`, called from `resolve()` for that option. A delivery type
rule needs no code, because the capabilities lookup sends the delivery type, and a combination rule
needs none because the capabilities `requires` and `excludes` give it.

### A toggle on the product

A product toggle is not generic: each one is a Magento EAV attribute with its own reader. Do these
steps in this order:

1. **Install the attribute.** Add a step in `Setup\UpgradeData::upgrade()`, gated with
   `version_compare($context->getVersion(), '<next release>', '<')`, that calls
   `$eavSetup->addAttribute()` for `myparcel_<name>`. Do not change an older step: an installed shop
   does not run it again. Do not change `setup_version` by hand; the release does that.
2. **Translate it.** Add the label and the note to every locale file in `i18n/` except `en_US.csv`.
3. **Name it for the readers.** Add the name without the `myparcel_` prefix to
   `Service\ProductAttributes::ATTRIBUTES`, so that one load reads it with the others.
4. **Read it where it applies.** An attribute that forces the shipment option of the same name goes
   in `ShipmentOption::FORCED_OPTIONS`: `ShipmentOptionsResolver::getOptionFromProducts()` then
   reads it for the export and the checkout, as it reads `age_check`. The checkout then also rules out
   every package type that cannot carry the option. Read any other attribute in
   `Service\CartShippingRules`, as `priority_delivery` is read.
5. **Test it.** Test the reader with a product that has the attribute on, and with one that has it
   off.

Use `ProductAttributes` to read the attribute, never the EAV tables: Adobe Commerce keys those tables
on `row_id`.
