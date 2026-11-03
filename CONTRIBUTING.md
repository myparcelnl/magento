# Contributing

## Adding a shipment option

An option that capabilities offer needs no code. `CapabilitySet::optionsFor()` derives its module
name from the capabilities response key (`noTracking` becomes `no_tracking`). The shipment options
modal renders it under a label read from that name and stores it on the order.
`ShipmentOptionsResolver::resolve()` decides it, and `OrderExportOptions` sends it when the SDK has a
setter. Combination rules come from the capabilities `requires` and `excludes`, which `resolve()`
applies. At export, the module leaves off an option that capabilities do not offer for the shipment.
The settings form adds an `Automate '<label>'` toggle for it, or `<label>` and `<label> fee` for a
mailbox option.

The option's label and each settings form text is a msgid with a row in every locale file in `i18n/`
except `en_US.csv`. The form builds some msgids from the label, so a new label needs a row for each of
them; the facts below say which. `SettingsFormTranslationsTest` fails when an option in
`ShipmentOption::DEFINITIONS` lacks a row.

A `toggle` option needs its snake_case key in `RefShipmentShipmentOptions::setters()`:
`OrderExportOptions` throws a `LogicException` without one. The form and the export take only an
option that `ShipmentOption::isSendable()` accepts: a yes/no field of the SDK shipment model that the
SDK maps (not `tracked`), or an amount that the export fills itself (insurance). An option
with only a label, such as `extra_assurance`, needs such a field. If the SDK does not know the
option, update the SDK first. The key in the request body comes from `ShipmentOptionMapper`; the
module keeps no alias.

Add code only for what capabilities cannot say.

### A row in `ShipmentOption::DEFINITIONS`

Everything else the module knows about an option is one row in `ShipmentOption::DEFINITIONS`. Set
only the facts the option needs. The docblocks of `ShipmentOption::FLAGS` and `ShipmentOption::TEXTS`
say what each fact does.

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
- **A place in the fail-open form:** `toggle`. Each toggle is also a key stored on every order.
  `Tests/Unit/Model/Shipment/ShipmentOptionParityTest.php` fails when a toggle does not reach the
  shipment that the API receives.
- **An option that an order must keep:** `keepAtCheckout`, as for the age check of an 18+ order. The
  checkout then sends the option in its capabilities lookup, and does not offer a carrier, package
  type or delivery type that cannot carry it.

The row order is the order of every option list: the REST v1 `shipmentOptions` and the New Shipment
form.

### An option in the checkout

`checkout` adds the settings fields, the fee in the rate and the price in the widget. The checkout
widget must support the option, and `Service\CheckoutCarrierSettings::getCarrierSettings()` must
switch it on:

1. Add its `allow<Name>` key, from `hasOption()` and `delivery/<name>_active`, as `signature` does.
   `Service\CheckoutChoiceGuard` reads that key at Place order and leaves out an option that has none.
2. Add a `<name>_title` row to `Catalogue::TITLES` with the fact `option:<name>`, and pass the title
   to the widget with the other titles.

### A rule that capabilities do not give

Read the rule in `Model\Source\DefaultOptions::getSourceOf()`, as for a product toggle. The New
Shipment form and the export both read `DefaultOptions`, so they agree. A rule in
`ShipmentOptionsResolver` is not enough: only the export calls `resolve()`. A delivery type rule needs
no code, because the capabilities lookup sends the delivery type.

### A toggle on the product

A product toggle is not generic: each one is a Magento EAV attribute with its own reader. Do these
steps in this order:

1. **Install the attribute.** Add a step in `Setup\UpgradeData::upgrade()`, gated with
   `version_compare($context->getVersion(), '<next release>', '<')`. Call
   `$eavSetup->addAttribute(Product::ENTITY, 'myparcel_<name>', …)` with `DEFAULT_ATTRIBUTES`, a
   `label` and a `note`. An attribute that forces an option (step 4) is a select with a source of
   three values, Default (empty), No and Yes, as `myparcel_age_check` with `Model\Source\AgeCheckOptions`:
   a product saved as No stores `'0'`, which overrides the carrier's default option. Any other
   attribute takes `'input' => 'boolean'`. Do not change an older step: an installed shop does
   not run it again. Do not change `setup_version` by hand; the release does that.
2. **Sort it.** Add `myparcel_<name>` to `Setup\Migrations\SortProductAttributes::ORDER`, and run
   `$this->sortProductAttributes->run($eavSetup)` at the end of the new step. The sort must run after
   the last `addAttribute`, or the new attribute goes to the end of the group.
3. **Translate it.** Add the `label` and the `note` to every locale file in `i18n/` except `en_US.csv`.
4. **Name it for the readers.** Add a constant without the `myparcel_` prefix to
   `Service\ProductAttributes`, and add it to `ATTRIBUTES`, so that one load reads it with the others.
5. **Read it where it applies:**
   - An attribute that forces the shipment option of the same name: give the option the
     `keepAtCheckout` flag in `ShipmentOption::DEFINITIONS`. `ShipmentOptionsResolver::getOptionFromProducts()`
     then reads it, `Model\Source\DefaultOptions::getSourceOf()` returns `OptionSource::PRODUCT`, as for
     `age_check`, and the checkout rules out every package type that cannot carry the option. The New
     Shipment form and the export both read `DefaultOptions`, so they show the same default, and the
     exclusion ranking sees the product as the source.
   - Any other attribute decides what the consumer may choose at checkout: read it in
     `Service\CartShippingRules`. `priority_delivery` is the example of a boolean attribute.
6. **Test it.** Test the reader with a product that has the attribute on, and with one that has it
   off. `Tests/Helpers/DeliveryOptionsFixtures.php` takes every toggle from `ShipmentOption::DEFINITIONS`.

Use `ProductAttributes` to read the attribute, never the EAV tables: Adobe Commerce keys those tables
on `row_id`.
