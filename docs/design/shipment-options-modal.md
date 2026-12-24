# Shipment options modal

The modal lets a merchant change the MyParcel options of an order, save them on the order, and
export or retry with them, like the PDK modal in WooCommerce and PrestaShop. On a shipment page,
"Save & export" is the retry: the export sends every track without a MyParcel id again.

## Storage

The options live on the order, in `sales_order.myparcel_delivery_options`. A shipment has none.
A stored toggle option is tri-state: `null` inherits, `true` is on, `false` is off. A stored
`false` beats every default, an 18+ product included.

- The checkout widget writes `false` for an option the customer did not tick. Every checkout write
  turns it into `null` (`DeliveryOptions::inheritUnticked()`), and the 6.0.0 upgrade does the same
  to older rows (`Setup\Migrations\ShipmentOptionsFalseToNull`).
- A save writes only the fields the merchant changed (`OptionChanges`), so a later configuration
  change still reaches the others.
- An option the merchant switches on also goes in `merchantOptions`, which ranks it above the
  checkout in an `excludes` conflict (`OptionSource`).
- Insurance is an amount, not tri-state: `null` inherits, `0` is off, and an amount above 0 is on.
  A save puts insurance in `merchantOptions` only for an amount above 0.

## Delivery

The modal of one order has one "Delivery" list, which the refresh endpoint fills
(`Controller/Adminhtml/ShipmentOptions/Refresh`, `DeliveryList`):

- "No date" holds standard and express. Each date that `/delivery_options` offers gets a group, and
  "Pickup" opens a list of the locations near the shipping address (`PickupLocations`).
- Capabilities decide which delivery types and options the selection allows. The lookup sends the
  delivery type and the ticked options. An option that the selection does not allow is greyed out,
  not hidden, and a save sends it as off. The list holds every delivery type the carrier offers for
  the package type; a delivery the ticked options exclude is hidden in the list and returns when
  the option is unticked, without a rebuild. When the merchant ticks an option, the modal also ticks the
  options in its `requires` list.
- The list preselects the stored delivery. When the list does not offer it, a stored delivery of the
  same carrier whose type the list cannot choose (same day, early morning) stays as an extra entry
  under its date, and stays selected whatever options are ticked. A stored pickup that capabilities
  do not offer is not kept: the modal hides the "Pickup" group and moves to the first allowed entry.
  Otherwise, for example a date in the past, the list preselects its first entry. When the ticked
  options exclude the selection, the list moves to the first entry they allow. On open, the option
  block follows the selected delivery.
- The modal asks for the dates on open and on a carrier or package type change. A change of delivery
  or of an option refreshes only what capabilities allow.
- When the dates cannot be read, a stored delivery of the same carrier stays in the list, and a warning
  says that the dates could not be loaded.
- A pickup list loads per carrier and per age check: an age check, ticked or stored, leaves out parcel
  lockers. The list shows only what `/pickup_locations` returns. It preselects the location the
  merchant clicked when the list has it, also after a reload, else the stored one when the list has
  it. Pickup of the same carrier without a clicked location keeps the stored location; after a carrier
  change the save refuses pickup without a location. A save that turns the age check on for a stored
  pickup checks that location against the list without parcel lockers, and refuses when it is not
  there, also in bulk.
- A save sends the delivery only when it is different from the stored one. `drop_off_day` follows a
  changed date. The save checks a changed delivery type against capabilities with the options that
  are on; when that answer is empty, the options do not go together and the answer without options
  decides. The modal and the save use the same rule, `CapabilitiesLookup::forTickedOptions()`.
- The bulk modal (more than one order) changes no delivery.

## Export

- A stored date before tomorrow, in the timezone of the order's store, is sent as no date
  (`Dating::convertDeliveryDate()`), as in the PDK. The API refuses a morning or evening delivery
  without a date, and the merchant corrects it in the modal.
- Saved dimensions go on a label and on an order v1 order. Without them, a label sends none and
  order v1 sends the SDK's 10 x 10 x 10 cm. Capabilities give no "required" flag for dimensions, so
  the form always shows the three fields and the API decides.
- `sales_order.myparcel_export_error` keeps why the last export of an order failed
  (`ExportErrorRecorder`). Order v1 refuses a chunk whole and names no order, so every order in the
  chunk gets the message.
