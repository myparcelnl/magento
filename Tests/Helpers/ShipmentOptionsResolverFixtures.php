<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptionsFactory;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Dating;
use MyParcelNL\Magento\Service\ShipmentOptionsResolver;

/**
 * Builds the resolver against mocked collaborators. Shared because the country and carrier guards
 * differ per option, so each option gets its own test file over the same construction.
 *
 * @param array<string,mixed> $chosen what the order's DefaultOptions answers, by option: on or off,
 *                                    and for insurance the saved amount. Other options get $defaultOptionSet.
 */
function createShipmentOptions(
    ?string                 $countryId,
    string                  $carrier,
    array                   $chosen,
    bool                    $defaultOptionSet = false,
    ?array                  $storedDeliveryOptions = null,
    ?CapabilitiesProvider $capabilities = null,
    ?DefaultOptions         $defaultOptions = null,
    ?string                 $exportedPackageType = null
): ShipmentOptionsResolver
{
    $order = createOrder([
        'getShippingAddress' => null === $countryId ? null : createAddress(['getCountryId' => $countryId]),
    ]);

    // Answers "not configured" for every setting, so resolve() reaches its own defaults rather
    // than a BadMethodCallException. An option that needs a real setting stubs it per test.
    $config = createConfig();

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->with(Config::class)->andReturn($config);
    $objectManager->shouldReceive('get')->with(Dating::class)->andReturn(datingOn(date('Y-m-d')));

    // Absent on purpose when no provider is supplied: the resolver must fall open on a capabilities
    // lookup it cannot make, and a test that stubs one would not prove that.
    if (null !== $capabilities) {
        // A real CapabilitiesLookup over the stubbed provider, so the request the resolver asks for is
        // the one the provider double asserts.
        $objectManager->shouldReceive('get')
            ->with(CapabilitiesLookup::class)
            ->andReturn(capabilitiesLookupOver($capabilities));
    }

    $defaultOptions = $defaultOptions ?? Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('hasOptionSet')->andReturnUsing(
        static fn(string $option): bool => (bool) ($chosen[$option] ?? $defaultOptionSet)
    )->byDefault();
    $defaultOptions->shouldReceive('hasDefaultOption')->andReturn($defaultOptionSet)->byDefault();
    $defaultOptions->shouldReceive('getDefaultInsurance')->andReturn((int) ($chosen[ShipmentOption::INSURANCE] ?? 0))->byDefault();
    $defaultOptions->shouldReceive('getSourceOf')->andReturn(null)->byDefault();

    $deliveryOptions = storedDeliveryOptions($storedDeliveryOptions);

    return new ShipmentOptionsResolver(
        $defaultOptions,
        $order,
        $deliveryOptions,
        $objectManager,
        $carrier,
        null,
        // Production passes OrderExportOptions::effectivePackageTypeName(): the name of packageTypeToShip(),
        // or null where packageTypeToShip() throws. Defaulting to the stored type keeps a test that varies
        // only the checkout honest; a test about a different exported type passes the two apart.
        $exportedPackageType ?? $deliveryOptions->getPackageType()
    );
}

/** Null means an order carrying no delivery options, which the resolver reads as standard. */
function storedDeliveryOptions(?array $stored): DeliveryOptions
{
    if (null === $stored) {
        return DeliveryOptions::defaults();
    }

    // A pickup without a location is refused, which is noise for a test that only varies the type.
    if (DeliveryType::PICKUP_NAME === ($stored['deliveryType'] ?? null) && ! isset($stored['pickupLocation'])) {
        $stored['pickupLocation'] = [
            'location_name' => 'Test point',
            'location_code' => '1',
            'street'        => 'Teststraat',
            'number'        => '1',
            'postal_code'   => '1234AB',
            'city'          => 'Testdorp',
            'cc'            => 'NL',
        ];
    }

    return DeliveryOptionsFactory::create($stored);
}

/**
 * Resolver wired to a connection that records the select resolve() builds for the label description.
 *
 * @param array[]|null $shipmentItems the Magento shipment's items in memory, or null for the Order v1 path
 *
 * @return array{resolver: ShipmentOptionsResolver, select: object}
 */
function createLabelDescriptionResolver(?array $shipmentItems, string $template, array $rows = [], ?string $deliveryDate = null): array
{
    $recorder = new class {
        public string $table     = '';
        public array  $columns   = [];
        public array  $wheres    = [];
        public array  $from      = [];
        public ?int   $limit     = null;
        public string $order     = '';
        public int    $fetchAlls = 0;
    };

    $select = Mockery::mock();
    $select->shouldReceive('from')->andReturnUsing(
        function (array $from, $columns = null) use (&$select, $recorder) {
            $recorder->table = (string) reset($from);
            $recorder->from  = null === $columns ? [] : (array) $columns;

            return $select;
        }
    );
    $select->shouldReceive('order')->andReturnUsing(function (string $order) use (&$select, $recorder) {
        $recorder->order = $order;

        return $select;
    });
    $select->shouldReceive('limit')->andReturnUsing(function (int $limit) use (&$select, $recorder) {
        $recorder->limit = $limit;

        return $select;
    });
    $select->shouldReceive('columns')->andReturnUsing(function (array $columns) use (&$select, $recorder) {
        $recorder->columns = $columns;

        return $select;
    });
    $select->shouldReceive('where')->andReturnUsing(function (string $cond, $value = null) use (&$select, $recorder) {
        $recorder->wheres[$cond] = $value;

        return $select;
    });

    $connection = Mockery::mock(AdapterInterface::class);
    $connection->shouldReceive('select')->andReturn($select);
    $connection->shouldReceive('fetchAll')->andReturnUsing(static function () use ($rows, $recorder) {
        $recorder->fetchAlls++;

        return $rows;
    });

    $resource = Mockery::mock(ResourceConnection::class);
    $resource->shouldReceive('getConnection')->andReturn($connection);
    $resource->shouldReceive('getTableName')->andReturnUsing(fn (string $name) => $name);

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')
        ->with(Config::class)
        ->andReturn(createConfig(['print/label_description' => $template]));
    $objectManager->shouldReceive('get')->with(ResourceConnection::class)->andReturn($resource);
    $objectManager->shouldReceive('get')->with(Dating::class)->andReturn(datingOn(date('Y-m-d')));

    // resolve() also reads insurance and the toggles; they stay off here.
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getDefaultInsurance')->andReturn(0);
    $defaultOptions->shouldReceive('hasOptionSet')->andReturn(false);
    $defaultOptions->shouldReceive('getSourceOf')->andReturn(null);

    $resolver = new ShipmentOptionsResolver(
        $defaultOptions,
        createOrder(['getId' => 7]),
        storedDeliveryOptions(null === $deliveryDate ? null : ['date' => $deliveryDate, 'deliveryType' => DeliveryType::STANDARD_NAME]),
        $objectManager,
        'postnl',
        null === $shipmentItems ? null : createShipment([
            'getAllItems' => array_map('createShipmentItem', $shipmentItems),
        ])
    );

    return ['resolver' => $resolver, 'select' => $recorder];
}
