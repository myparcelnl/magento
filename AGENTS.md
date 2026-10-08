# MyParcel Magento module (MyParcelNL_Magento)

The Magento 2 module for MyParcel shipping: labels, delivery options in the checkout, and several carriers. It is the Magento adapter layer on top of the MyParcel PHP SDK.

## MyParcel stack

This module is not built on the PDK. The other plugins ([myparcelnl/woocommerce](https://github.com/myparcelnl/woocommerce), [myparcelnl/prestashop](https://github.com/myparcelnl/prestashop)) are thin adapters on top of [myparcelnl/pdk](https://github.com/myparcelnl/pdk) and [myparcelnl/js-pdk](https://github.com/myparcelnl/js-pdk). Their rules, and tools such as `pdk-dev`, do not apply here.

What this module shares with the stack:

- [myparcelnl/sdk](https://github.com/myparcelnl/sdk) does all API communication. The names and ids of carriers, delivery types and package types come from the SDK. The module keeps only the name maps (`NAMES_IDS_MAP` and `V2_NAMES_MAP`) in `src/Model/Shipment/` until INT-1563, see `docs/sdk-v11.md`. Do not add other definitions of them.
- The checkout loads the delivery options widget ([myparcelnl/delivery-options](https://github.com/myparcelnl/delivery-options)) from the jsdelivr CDN, in `view/frontend/requirejs-config.js`.

Only change code in this repository. When a task needs an SDK change, explain the change to the user and do not make it.

## Commands

Run Magento CLI commands from the root of your local Magento install, as `php -dmemory_limit=-1 bin/magento`.

| After a change to | Run |
| --- | --- |
| PHP | `cache:clean`, `setup:upgrade`, `setup:di:compile` |
| JavaScript | `pnpm install` in this module when dependencies changed, then `setup:static-content:deploy`, `cache:clean` |
| XML configuration | `cache:clean config` |
| Database schema | `setup:upgrade` |

## Testing

Run `vendor/bin/pest`, or `vendor/bin/pest --filter=WeightTest` for one test. Tests use Pest with Mockery and live in `Tests/Unit/`.

CI runs Pest on PHP 8.1 to 8.4. PHP 7.4 and 8.0 are in `composer.json` but are not tested: no compatible `magento/framework` resolves on those versions.

## Architecture

```
Magento order -> builder (src/Service/Export/) -> SDK v11 Shipment or Fulfilment Order -> MyParcel API
      ^                                                                                |
      +------------------------------ Track & Trace update -----------------------------+
```

- **Builders** (`src/Service/Export/`) make SDK models from Magento data. Never pass a Magento object to the SDK directly. `src/Adapter/` holds the delivery options that are stored on the order. `src/Model/Shipment/` holds the definitions (carriers, package types, delivery types, options) and value objects; services go in `src/Service/`. A service is code that decides or builds something, also when it is static and holds no state. The capabilities services are in `src/Service/Capabilities/`, their value objects (`CapabilitySet`, `InsuranceRange`, `WeightRange`) in `src/Model/Shipment/Capabilities/`.
- **Export** (`Service\Export\ShipmentExportService`) groups shipments per API key, sends them in chunks and makes the SDK calls. The collections (`src/Model/Sales/MagentoOrderCollection.php`, `MagentoShipmentCollection.php`) select the orders and shipments, build them, and pass the result to it. An export goes: controller, then collection, then builder, then export service, then SDK. The order grid controller (`Controller/Adminhtml/Order/CreateAndPrintMyParcelTrack.php`) starts an export through `Service\Export\OrderGridExport`. `Observer\NewShipment` exports through `Service\Export\NewShipmentExport`, and `MagentoOrderCollection::setFulfilment()` sends PPS chunks through `Service\Export\FulfilmentExport`. The status cron (`Cron\UpdateStatus`) selects orders with `Service\TrackTrace\StatusOrderSelection`, gets PPS barcodes from Order v1 with `Service\TrackTrace\PpsBarcodeUpdate`, and polls the status with `MagentoCollection::updateMagentoTrack()`.
- **Carrier** (`src/Model/Carrier/Carrier.php`) is one Magento carrier, `myparcel`, that dispatches to the MyParcel carriers.
- **Config** (`src/Service/Config.php`) holds the config path constants. `Config::getCarrierPath()` derives a carrier's settings prefix from its name. Use the constants, not config paths as strings.
- **PPS export** (`FulfilmentOrderBuilder`, `MagentoOrderCollection::setFulfilment()`): an account with the `LEGACY_ORDER_MANAGEMENT` feature exports whole orders to the Order v1 API; every other account creates shipments. Code and docs also call it "fulfilment" or "Order v1". See `docs/sdk-v11.md`.
- **Package type** (`src/Service/PackageTypeResolver.php`) decides the package type (digital stamp, mailbox, package small) from weight, carrier config and the products in the cart. `Model\Quote\Checkout` first rules out what capabilities and forced options do not allow. `src/Service/CartShippingRules.php` answers what the cart's products and the carrier's settings force or forbid. Both services hold no state of their own; `Tests/Unit/Service/StatelessServicesTest.php` keeps them that way.
- **Insurance** is a range per carrier from the account's contract definitions (`ContractDefinitions::insuranceRangeFor()`, `Model\Shipment\Capabilities\InsuranceRange`). `Service\Settings\Validator\InsuranceAmount` checks each insurance amount setting against it on save.

### REST API (`src/Model/Rest/`)

A new versioned endpoint has an interface in `src/Api/`, an endpoint class that extends `AbstractEndpoint`, one request and one resource class per version, and entries in `etc/webapi.xml` and `etc/di.xml`. Versions come from the `Content-Type` and `Accept` headers, see [ADR-0011](https://github.com/mypadev/engineering-adr/blob/main/01-adr/0011-api-versioning-via-headers.md). Errors are RFC 9457 `ProblemDetails`.

The response plugins are in `src/Plugin/Magento/Framework/Webapi/Rest/Response/`.

An endpoint that must accept an API access token follows [`docs/design/adding-a-token-accessible-rest-endpoint.md`](docs/design/adding-a-token-accessible-rest-endpoint.md).

### Admin settings

`Service\Settings\Blueprint\Generator` generates the admin settings per scope from the contract definitions of the scope's API key. Field templates and the module-owned lists are in `Service\Settings\Blueprint\Catalogue`. The form's value objects (`Blueprint`, `Section`, `Group`, `Field`, `CarrierShape`) are in `src/Model/Settings/Blueprint/`. The form's paths at a scope are also the save allow-list in `Observer\ConfigChange`.

`config:set` and `config:show` accept a path that the form offers at any scope, through the `PathValidator` plugin `Plugin\Magento\Config\GeneratedSettingsPathValidator`. A CLI save does not run `Observer\ConfigChange`, so its setting validators and the api key import do not run.

To add a setting:

1. Add a `Field` to its group in `Catalogue`, and its label and tooltip to `i18n/`. While `Tests/Unit/Service/Settings/Blueprint/GeneratorParityTest.php` exists, it pins the form against `Tests/Fixtures/dynamic-settings-legacy.json`, a copy of the deleted `etc/dynamic_settings.json`: name a moved or changed path there.
2. Give it a value with `withDefault()` if it needs one before a merchant saves it. A switch that turns on a carrier, a delivery type, an option or a fee defaults to `'0'`. `etc/config.xml` holds no settings form defaults: `App\Config\Source\GeneratedDefaults` supplies them at default scope, below every saved row.
3. For a custom widget, give the field a `frontend_model`: a block in `src/Block/System/Config/Form/`. For a note computed at render time under a plain control, give it a `note_model` (`withNoteModel()`): a block that implements `NoteProviderInterface`.
4. Save with `Magento\Framework\App\Config\Storage\WriterInterface::save()`.
5. To check whether a scope has its own value, use `Settings::hasOwnValue($path, $scope, $scopeId)`. It does not fall back to the parent scope.

### Database

The module adds the columns `track_status`, `track_number`, `drop_off_day`, `myparcel_carrier` and `myparcel_export_error` to `sales_order`. The schema is in `src/Setup/UpgradeSchema.php`.

A shipment option stored in `myparcel_delivery_options` is tri-state: `null` inherits, `true` is on, `false` is off. A checkout write turns the widget's `false` into `null`. See [`docs/design/shipment-options-modal.md`](docs/design/shipment-options-modal.md).

### Adding a carrier

A carrier that capabilities report needs no code, and the module lists no carrier. Its paths derive from its name through `Config::getCarrierPath()`, and `Carrier::idFor()` reads its id from the SDK's carrier table, so the settings form, the New Shipment form and the checkout offer it. A carrier the SDK does not know yet renders with its delivery and pickup switches disabled: update the SDK. Do not add a per-carrier exception to `Catalogue`: a fact about a carrier comes from capabilities or from the account's `general_settings`, as the international mailbox flag does.

### Adding a shipment option

Use the `add-shipment-option` skill. It follows "Adding a shipment option" in
[`CONTRIBUTING.md`](CONTRIBUTING.md), which also covers a toggle on the product.

## Module rules

These rules are specific to this module. A reviewer can not read them from the code.

- `src/Facade/Facade.php` and `src/Facade/Logger.php` use the ObjectManager on purpose, as a static service locator. New code may log through the static `Logger` facade, at any PSR-3 level. Other new code uses constructor injection.
- About twenty older classes still call `ObjectManager::getInstance()`. That is known debt. Do not copy it, and do not report it in a review of a change that does not touch it.
- An around plugin needs a docblock that says why a before or after plugin is not enough. `ProblemDetailsError` is an example: it skips `$proceed()` so that Magento does not render the exception.
- Setup scripts check that a table or column exists before they change it (`isTableExists()`, `tableColumnExists()`). Data migrations go in `src/Setup/Migrations/`.
- `print/weight_indication` (the weight type) exists at default scope only: product `weight` is a global attribute, so one weight type applies to every store. `WeightTypeNote` warns when an installation makes `weight` scoped.
- A test does not call a private method, read or set a private property, or skip a constructor through reflection. Move the logic into a service that the test can build.
- Every external host that the frontend loads needs an entry in `etc/csp_whitelist.xml`.
- User-facing strings use `__()`, with a translation in every locale file in `i18n/`. `en_US.csv` is the exception: it holds only the English texts that differ from the source string.

## Documentation

- Requirements are in `docs/` (business requirements, functional requirements, technical requirements, user stories). ADRs are in [mypadev/engineering-adr](https://github.com/mypadev/engineering-adr/tree/main/01-adr), not here.
- [`docs/sdk-v11.md`](docs/sdk-v11.md) says why the module owns its shipment domain layer, where it differs from `myparcelnl/pdk` on purpose, which vocabulary each boundary takes, the three money scales, and which SDK defects it works around. Read it before you change `src/Model/Shipment/` or `src/Service/Export/`.
- Core API spec: `https://api.myparcel.nl/openapi.min.json`. Order API spec, with the enums and `ShipmentOptions`: `https://order.api.myparcel.nl/openapi.json`.

## Versioning

semantic-release sets the version in `composer.json`, `package.json` and `etc/module.xml`, through `private/updateVersion.js`.

Pull requests target `main`. There is no `develop` branch. A merge to `main` does not release: start a release by hand with the "Release" workflow (`.github/workflows/release.yml`).
