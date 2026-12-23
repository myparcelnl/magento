<?php

declare(strict_types=1);

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Dating;
use MyParcelNL\Magento\Service\Export\CustomsDeclarationBuilder;
use MyParcelNL\Magento\Service\Export\FulfilmentRecipients;
use MyParcelNL\Magento\Service\Export\OrderShipmentOptions;
use MyParcelNL\Magento\Service\Export\RecipientFields;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\Export\ShipmentBuilder;
use MyParcelNL\Magento\Service\Export\ShipmentValidator;
use MyParcelNL\Magento\Service\ProductAttributes;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Sdk\Services\CountryCodes;
use MyParcelNL\Sdk\Services\CountryService;
use Psr\Log\LoggerInterface;

/** The ObjectManager that OrderShipmentOptions reads its collaborators from. */
function orderShipmentOptionsObjectManager(Config $config, ?CapabilitySet $capabilities = null): ObjectManagerInterface
{
    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->with(JsonSerializer::class)->andReturn(new JsonSerializer());
    $objectManager->shouldReceive('get')->with(Config::class)->andReturn($config);
    $objectManager->shouldReceive('get')->with(Dating::class)->andReturn(datingOn(date('Y-m-d')));

    if (null !== $capabilities) {
        $provider = Mockery::mock(CapabilitiesProvider::class);
        $provider->shouldReceive('forApiKey')->andReturn($capabilities);
        $objectManager->shouldReceive('get')->with(CapabilitiesLookup::class)->andReturn(capabilitiesLookupOver($provider));
    }

    return $objectManager;
}

/**
 * An OrderShipmentOptions for an order to $countryId with $stored as its delivery options column,
 * through its constructor. The real resolver runs over $configValues, and over $capabilities as the
 * answer to every capabilities request; without them it falls open.
 *
 * @param array<string,mixed> $chosen the options the order holds on, as DefaultOptions answers them
 */
function createOrderShipmentOptions(
    array          $chosen,
    ?array         $stored,
    DefaultOptions $defaultOptions,
    array          $configValues = [],
    string         $countryId = 'NL',
    ?CapabilitySet $capabilities = null
): OrderShipmentOptions {
    $defaultOptions->shouldReceive('getCarrierName')->andReturn('postnl')->byDefault();
    $defaultOptions->shouldReceive('hasOptionSet')->andReturnUsing(
        static fn(string $option): bool => (bool) ($chosen[$option] ?? false)
    )->byDefault();
    $defaultOptions->shouldReceive('hasDefaultOption')->andReturn(false)->byDefault();
    $defaultOptions->shouldReceive('getSourceOf')->andReturn(null)->byDefault();
    $defaultOptions->shouldReceive('getDefaultInsurance')->andReturn(0)->byDefault();

    $objectManager = orderShipmentOptionsObjectManager(createConfig($configValues), $capabilities);

    $order = createOrder([
        'getShippingAddress' => createAddress(['getCountryId' => $countryId]),
        'deliveryOptions'    => null === $stored ? '' : json_encode($stored),
    ]);

    // The resolver logs what it cannot resolve, such as the insurance range without capabilities.
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    return new OrderShipmentOptions($objectManager, $order, $defaultOptions);
}

/**
 * Config as the export builders read it: one key for every store, or a key only store
 * $apiKeyStoreId resolves to.
 */
function createExportConfig(?string $apiKey, ?int $apiKeyStoreId = null, array $extraValues = []): Config
{
    return null === $apiKeyStoreId
        ? createConfig(['api/key' => $apiKey] + $extraValues)
        : createConfig($extraValues, [], [$apiKeyStoreId => ['api/key' => $apiKey]]);
}

/** A StoredAccount whose every store and key has the listed proposition at home in $countryCode. */
function storedAccountAt(string $countryCode): StoredAccount
{
    $proposition = null;

    foreach (Proposition::ids() as $id) {
        if ($countryCode === Proposition::forId($id)->getCountryCode()) {
            $proposition = Proposition::forId($id);
        }
    }

    return Mockery::mock(StoredAccount::class, [
        'propositionForStore'  => $proposition,
        'propositionForApiKey' => $proposition,
        'homeCountryForStore'  => $countryCode,
        'homeCountryForApiKey' => $countryCode,
    ]);
}

/**
 * The object manager both export builders resolve their collaborators through, and the static
 * singleton their DefaultOptions reaches for, for an account at home in $homeCountry. Returned so a
 * caller can add its own expectations.
 */
function mockExportObjectManager(Config $config, string $homeCountry = CountryCodes::CC_NL): ObjectManagerInterface
{
    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->with(Config::class)->andReturn($config);
    $objectManager->shouldReceive('get')->with(JsonSerializer::class)->andReturn(new JsonSerializer());
    $objectManager->shouldReceive('get')->with(Weight::class)->andReturn(new Weight($config));
    $objectManager->shouldReceive('get')->with(ShipmentApiProvider::class)
        ->andReturn(createShipmentApiProvider($config));
    $objectManager->shouldReceive('get')->with(ShipmentValidator::class)->andReturn(new ShipmentValidator());
    $objectManager->shouldReceive('get')->with(Dating::class)->andReturn(datingOn(date('Y-m-d')));
    $storedAccount = storedAccountAt($homeCountry);
    $objectManager->shouldReceive('get')->with(StoredAccount::class)->andReturn($storedAccount);
    $objectManager->shouldReceive('get')->with(RecipientFields::class)->andReturn(new RecipientFields());
    $objectManager->shouldReceive('get')->with(FulfilmentRecipients::class)
        ->andReturn(new FulfilmentRecipients(new RecipientFields()));
    $objectManager->shouldReceive('get')->with(CountryService::class)->andReturn(new CountryService());
    // Never reached from a German address (customs is ROW-only), but the constructor fetches it.
    $objectManager->shouldReceive('get')->with(CustomsDeclarationBuilder::class)
        ->andReturn(new CustomsDeclarationBuilder($objectManager, $config, new Weight($config)));
    $objectManager->shouldReceive('create')
        ->with('Magento\Framework\Message\ManagerInterface')
        ->andReturn(Mockery::mock(ManagerInterface::class));

    // DefaultOptions, constructed for real inside the builders, reaches for the static
    // ObjectManager singleton rather than the instance injected above: for Config, for the
    // account's proposition, and for the product age check attribute, which answers "no opinion" here.
    mockAttributeValueLookup('', [Config::class => $config, StoredAccount::class => $storedAccount]);

    return $objectManager;
}

/**
 * Create a ShipmentBuilder that runs the real constructor and the real build().
 *
 * $checkoutDeliveryOptions must carry a `deliveryType` key, or DeliveryOptionsFactory throws.
 * The address is in Germany, so age check and customs logic never activate. With $apiKeyStoreId
 * null, every store resolves to the key; pass one to make only that store resolve.
 *
 * @param Config|null $config replaces the config made from $apiKey and $apiKeyStoreId
 *
 * @return array{0: ShipmentBuilder, 1: \Magento\Sales\Model\Order\Shipment\Track}
 */
function createConvertibleShipmentBuilder(
    array $checkoutDeliveryOptions,
    ?string $apiKey = 'test-api-key',
    int $orderStoreId = 1,
    ?int $apiKeyStoreId = null,
    array $shipmentOverrides = [],
    ?Config $config = null
): array {
    $objectManager = mockExportObjectManager($config ?? createExportConfig($apiKey, $apiKeyStoreId));

    $address = createAddress(['getCountryId' => 'DE', 'street' => 'Musterstrasse 1']);
    $order   = createOrder([
        'getShippingAddress' => $address,
        'getStoreId'         => $orderStoreId,
        'deliveryOptions'    => json_encode($checkoutDeliveryOptions),
    ]);
    $shipment = createShipment(['getShippingAddress' => $address, 'getOrder' => $order] + $shipmentOverrides);
    $track    = createShipmentTrack(['getShipment' => $shipment]);

    return [new ShipmentBuilder($objectManager, $order), $track];
}

/**
 * Stub the static ObjectManager singleton that the product attribute reads resolve through, not the
 * instance injected into the class under test.
 *
 * Each filtered id comes back as a product that answers $value for every attribute. An empty string
 * is a product that says nothing: the "no opinion" tier.
 *
 * @param string|array<string,string|int> $value      one value for every attribute, or column => value
 *                                                    (column without `myparcel_`; a missing one is '')
 * @param array<class-string, mixed>      $alsoBind   extra bindings resolved from the same singleton
 */
function mockAttributeValueLookup($value, array $alsoBind = []): void
{
    $filtered = [];

    $collection = Mockery::mock(ProductCollection::class);
    $collection->shouldReceive('addIdFilter')->andReturnUsing(
        static function (array $ids) use (&$filtered, $collection) {
            $filtered = $ids;

            return $collection;
        }
    );
    $collection->shouldReceive('addAttributeToSelect')->andReturnSelf();
    $collection->shouldReceive('getItems')->andReturnUsing(
        static function () use (&$filtered, $value): array {
            $products = [];

            foreach ($filtered as $id) {
                $product = Mockery::mock();
                $product->shouldReceive('getId')->andReturn($id);
                $product->shouldReceive('getData')->andReturnUsing(
                    static function (string $key) use ($value) {
                        return is_array($value) ? (string) ($value[substr($key, strlen('myparcel_'))] ?? '') : $value;
                    }
                );
                $products[] = $product;
            }

            return $products;
        }
    );

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('create')->with(ProductCollection::class)->andReturn($collection);

    // The age check reads through the request's shared reader, so the singleton has to answer for it.
    $objectManager->shouldReceive('get')
                  ->with(ProductAttributes::class)
                  ->andReturn(new ProductAttributes($objectManager));

    // This helper owns the singleton, so mockLoggerFacade() cannot also be called. An order with no
    // resolvable insurance range logs a notice, and that has to land somewhere.
    $objectManager->shouldReceive('get')->with(LoggerInterface::class)
        ->andReturn(makePermissiveLogger());
    $objectManager->shouldReceive('get')->with(CountryService::class)->andReturn(new CountryService());

    foreach ($alsoBind as $class => $instance) {
        $objectManager->shouldReceive('get')->with($class)->andReturn($instance);
    }

    ObjectManager::setInstance($objectManager);
}
