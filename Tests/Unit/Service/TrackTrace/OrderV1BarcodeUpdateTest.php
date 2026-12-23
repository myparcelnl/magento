<?php

declare(strict_types=1);

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Api\ShipmentStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1Client;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1BarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderCollection;
use MyParcelNL\Sdk\Model\Fulfilment\Order as SdkOrderV1;

/**
 * Pins the grouping of Order v1 orders per API key, the isolation between accounts, and that no store is
 * matched against another store's response.
 */

/** Store 1 resolves to KEY_A, store 2 to KEY_B, store 3 to nothing at all. */
function createApiKeysPerStoreConfig(): MyParcelNL\Magento\Service\Config
{
    return createConfig([], [], [
        1 => ['api/key' => 'KEY_A'],
        2 => ['api/key' => 'KEY_B'],
    ]);
}

/**
 * @param array<int,array{increment_id:string,entity_id:string,store_id:string}> $orderRows
 * @param array<string,OrderCollection>                                    $responses
 * @param Order[]                                                          $alsoLoaded orders the order
 *        load returns besides the polled one, as a filter that matches too much would
 *
 * @return array{0: object, 1: MagentoOrderCollection} a recorder of the queried keys and of what
 *         was handed to the collection, and the collection the matched orders land in
 */
function runOrderV1BarcodeUpdate(
    array   $orderRows,
    array   $responses = [],
    array   $failingKeys = [],
    ?string $trackAfterChain = '3SREAL123',
    array   $alsoLoaded = []
): array {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('debug')->andReturnNull();
    $logger->shouldReceive('notice')->andReturnNull();
    $logger->shouldReceive('warning')->andReturnNull();

    // The selection has its own test; here it is mocked so these cases are about the per-key loop.
    $calls = new class {
        /** @var string[] in call order */
        public array $queriedKeys  = [];
        public array $orderV1ShipmentsByIncrementId = [];
        public array $options      = [];
        public array $orderRow     = [];
        public array $orderFilters = [];
        /** @var array<int,array{0: object, 1: array}> every loadRecentOrders() call: collection, order ids */
        public array $loads = [];
    };

    // What the order looks like *after* the chain: $trackAfterChain is what its MyParcel track ended
    // up holding, or null for an order the chain could give no track at all.
    $track = Mockery::mock(Magento\Sales\Model\Order\Shipment\Track::class);
    $track->shouldReceive('getCarrierCode')->andReturn(MyParcelNL\Magento\Model\Carrier\Carrier::CODE);
    $track->shouldReceive('getTrackNumber')->andReturn((string) $trackAfterChain);
    $track->shouldReceive('getOrderId')->andReturn(1);

    $shippableOrder = Mockery::mock(Order::class);
    $shippableOrder->shouldReceive('getId')->andReturn(1);
    $shippableOrder->shouldReceive('getIncrementId')->andReturn('100000001');
    $shippableOrder->shouldReceive('setData')->andReturnUsing(
        static function (string $key, $value) use ($shippableOrder, $calls) {
            $calls->orderRow[$key] = $value;

            return $shippableOrder;
        }
    );

    $orderResource = Mockery::mock(Magento\Sales\Model\ResourceModel\Order::class);
    $orderResource->shouldReceive('save')->andReturnSelf();

    // IteratorAggregate is named explicitly: a mock of the collection alone iterates nothing.
    $magentoOrders = Mockery::mock(
        Magento\Sales\Model\ResourceModel\Order\Collection::class . ', IteratorAggregate'
    );
    foreach (['addFieldToSelect', 'addAttributeToFilter', 'setPageSize', 'setOrder'] as $fluent) {
        $magentoOrders->shouldReceive($fluent)->andReturnSelf();
    }
    $magentoOrders->shouldReceive('addFieldToFilter')->andReturnUsing(
        static function (string $field, $condition) use ($magentoOrders, $calls) {
            $calls->orderFilters[] = [$field, $condition];

            return $magentoOrders;
        }
    );
    $magentoOrders->shouldReceive('getData')->andReturn($orderRows);
    $magentoOrders->shouldReceive('getIterator')->andReturnUsing(
        static function () use ($shippableOrder, $alsoLoaded) {
            return new ArrayIterator(array_merge([$shippableOrder], $alsoLoaded));
        }
    );

    $trackCollection = Mockery::mock(
        Magento\Sales\Model\ResourceModel\Order\Shipment\Track\Collection::class . ', IteratorAggregate'
    );
    foreach (['addFieldToSelect', 'addAttributeToFilter', 'setPageSize', 'setOrder'] as $fluent) {
        $trackCollection->shouldReceive($fluent)->andReturnSelf();
    }
    $trackCollection->shouldReceive('getData')->andReturn([]);
    $trackCollection->shouldReceive('getIterator')->andReturnUsing(
        static function () use ($track, $trackAfterChain) {
            return new ArrayIterator(null === $trackAfterChain ? [] : [$track]);
        }
    );

    $orderCollectionFactory = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\CollectionFactory::class);
    $orderCollectionFactory->shouldReceive('create')->andReturn($magentoOrders);
    $trackCollectionFactory = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory::class);
    $trackCollectionFactory->shouldReceive('create')->andReturn($trackCollection);

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    $orderSelection->shouldReceive('getOrdersAwaitingBarcode')->andReturn($orderRows);
    $orderSelection->shouldReceive('loadRecentOrders')->andReturnUsing(
        static function (MagentoOrderCollection $collection, array $orderIds) use ($calls): void {
            $calls->loads[] = [$collection, $orderIds];
        }
    );

    // Answers each key with a prepared collection, or throws for a key in $failingKeys, to stand in
    // for one unreachable account.
    $orderV1Client = Mockery::mock(OrderV1Client::class);
    $orderV1Client->shouldReceive('query')->andReturnUsing(
        static function (string $apiKey) use ($calls, $responses, $failingKeys): OrderCollection {
            $calls->queriedKeys[] = $apiKey;

            if (in_array($apiKey, $failingKeys, true)) {
                throw new RuntimeException('account unreachable');
            }

            return $responses[$apiKey] ?? new OrderCollection();
        }
    );

    $orderCollection = Mockery::mock(MagentoOrderCollection::class);
    foreach (['setOrderCollection', 'setNewMagentoShipment', 'setMagentoTrack', 'updateMagentoTrack'] as $fluent) {
        $orderCollection->shouldReceive($fluent)->andReturnSelf();
    }
    $orderCollection->shouldReceive('setOption')->andReturnUsing(
        static function (string $option, $value) use ($orderCollection, $calls) {
            $calls->options[$option] = $value;

            return $orderCollection;
        }
    );
    $orderCollection->shouldReceive('setOrderV1TrackData')
        ->andReturnUsing(static function (array $orderV1ShipmentsByIncrementId) use ($orderCollection, $calls) {
            $calls->orderV1ShipmentsByIncrementId = $orderV1ShipmentsByIncrementId;

            return $orderCollection;
        });

    $update = new OrderV1BarcodeUpdate(
        $orderSelection,
        createShipmentApiProvider(createApiKeysPerStoreConfig()),
        $orderV1Client,
        $orderResource,
        $orderCollectionFactory,
        $trackCollectionFactory
    );

    $update->update($orderCollection);

    return [$calls, $orderCollection];
}

it('issues one query per distinct API key', function () {
    [$calls] = runOrderV1BarcodeUpdate([
        ['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1'],
        ['increment_id' => '100000002', 'entity_id' => '2', 'store_id' => '1'],
        ['increment_id' => '100000003', 'entity_id' => '3', 'store_id' => '2'],
    ]);

    expect($calls->queriedKeys)->toBe(['KEY_A', 'KEY_B']);
});

it('never polls a store that has no API key of its own', function () {
    // Skipped, never lent another store's key. That would read one account's orders with
    // another account's credentials.
    [$calls] = runOrderV1BarcodeUpdate([
        ['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1'],
        ['increment_id' => '100000009', 'entity_id' => '9', 'store_id' => '3'],
    ]);

    expect($calls->queriedKeys)->toBe(['KEY_A']);
});

it('keeps updating the other accounts when one account fails', function () {
    [$calls, $orderCollection] = runOrderV1BarcodeUpdate(
        [
            ['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1'],
            ['increment_id' => '100000003', 'entity_id' => '3', 'store_id' => '2'],
        ],
        ['KEY_B' => new OrderCollection([shippedApiOrder('100000003')])],
        ['KEY_A']
    );

    expect($calls->queriedKeys)->toBe(['KEY_A', 'KEY_B']);
    $orderCollection->shouldHaveReceived('setNewMagentoShipment');
});

it('matches each account response only against that account\'s own orders', function () {
    // KEY_A's account answering with store 2's order must not update it: the order belongs to the
    // other account, and a shared id list would let the response cross over.
    [$calls, $orderCollection] = runOrderV1BarcodeUpdate(
        [
            ['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1'],
            ['increment_id' => '100000003', 'entity_id' => '3', 'store_id' => '2'],
        ],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000003')])]
    );

    expect($calls->queriedKeys)->toBe(['KEY_A', 'KEY_B']);
    $orderCollection->shouldNotHaveReceived('setNewMagentoShipment');
});

it('hands the barcode and the MyParcel shipment id to the collection', function () {
    // An Order v1 track has no myparcel_shipment_id, so updateMagentoTrack() cannot refresh it. Both
    // facts have to travel from the Order v1 response or the track keeps its placeholder.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123', 4242)])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [['barcode' => '3SMYPA123', 'shipmentId' => 4242]]]);
});

it('still carries the barcode when the response names no shipment id', function () {
    // order_shipments passes through the SDK as a raw array, so the id is read defensively.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [['barcode' => '3SMYPA123', 'shipmentId' => null]]]);
});

it('leaves an order the backoffice has not shipped yet completely alone', function () {
    // A concept order gets no Magento shipment and no placeholder track.
    [$calls, $orderCollection] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([conceptApiOrder('100000001')])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe([]);
    $orderCollection->shouldNotHaveReceived('setNewMagentoShipment');
});

it('writes the barcode to the order row when the chain could give it no track', function () {
    // No msi-source, or no shipment Magento would make. canShip() cannot tell that in advance:
    // createMagentoShipment() rolls its quantity change back on failure, so canShip() stays true.
    // Thus what the chain produced decides the fallback.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])],
        [],
        null
    );

    expect($calls->orderRow)->toBe(['track_number' => json_encode(['3SMYPA123'])]);
});

it('leaves the order row alone once the track carries the barcode', function () {
    // The track is where a barcode belongs: it is the only place a track & trace link can be stored.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])],
        [],
        '3SMYPA123'
    );

    expect($calls->orderRow)->toBe([]);
});

it('writes the barcodes on the order row while the track still holds a placeholder', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])],
        [],
        MyParcelNL\Magento\Service\TrackTrace\TrackNumber::EMPTY
    );

    expect($calls->orderRow)->toBe(['track_number' => json_encode(['3SMYPA123'])]);
});

it('loads only the shipped orders into the collection, by their int entity id', function () {
    // getData() gives every column as a string; the order load filters on entity ids.
    [$calls, $orderCollection] = runOrderV1BarcodeUpdate(
        [
            ['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1'],
            ['increment_id' => '100000002', 'entity_id' => '2', 'store_id' => '1'],
        ],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000002', '3SMYPA123')])]
    );

    expect($calls->loads)->toHaveCount(1)
        ->and($calls->loads[0][0])->toBe($orderCollection)
        ->and($calls->loads[0][1])->toBe([2]);
});

it('tells the collection not to add a second track to a shipment that has one', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001')])]
    );

    expect($calls->options)->toBe(['create_track_if_one_already_exist' => false]);
});

/*
 * An Order v1 order can hold several shipments, all created in one run: separate shipments side by
 * side are one order_shipments entry each. A multicollo is one entry instead, and its colli are
 * expanded from the shipment API by updateMagentoTrack(), so they are tested there.
 */

it('carries every shipped shipment of one Order v1 order', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([
            apiOrderWithShipments('100000001', [
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SA', 'id' => 1],
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SB', 'id' => 2],
            ]),
        ])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [
        ['barcode' => '3SA', 'shipmentId' => 1],
        ['barcode' => '3SB', 'shipmentId' => 2],
    ]]);
});

it('leaves a concept behind while carrying its shipped siblings', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([
            apiOrderWithShipments('100000001', [
                ['status' => ShipmentStatus::CONCEPT, 'barcode' => '3SA', 'id' => 1],
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SB', 'id' => 2],
            ]),
        ])]
    );

    // The first order_shipments entry is a concept; the shipped one after it still counts.
    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [['barcode' => '3SB', 'shipmentId' => 2]]]);
});

it('ignores a cancelled shipment among the shipped ones', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([
            apiOrderWithShipments('100000001', [
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SA', 'id' => 1],
                ['status' => ShipmentStatus::CANCELLED, 'barcode' => '3SB', 'id' => 2],
            ]),
        ])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [['barcode' => '3SA', 'shipmentId' => 1]]]);
});

it('reads an empty barcode as no barcode yet, as a missing one', function () {
    // '' would pass the selector's placeholder check, and the order would never be polled again.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([
            apiOrderWithShipments('100000001', [
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '', 'id' => 1],
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'id' => 2],
            ]),
        ])]
    );

    expect($calls->orderV1ShipmentsByIncrementId)->toBe(['100000001' => [
        ['barcode' => TrackNumber::PRINTED, 'shipmentId' => 1],
        ['barcode' => TrackNumber::PRINTED, 'shipmentId' => 2],
    ]]);
});

it('writes every barcode to the order row when the chain could give it no track', function () {
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([
            apiOrderWithShipments('100000001', [
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SA', 'id' => 1],
                ['status' => ShipmentStatus::PRINTED_MINIMUM, 'barcode' => '3SB', 'id' => 2],
            ]),
        ])],
        [],
        null
    );

    expect($calls->orderRow['track_number'] ?? null)->toBe(json_encode(['3SA', '3SB']));
});

it('loads the orders for the order row by entity id', function () {
    // A numeric increment id becomes an int array key, and MySQL compares an int with the varchar
    // column as a number: '100000001-1', the admin-edit copy, matches 100000001 as well.
    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])],
        [],
        null
    );

    expect($calls->orderFilters)->toContain(['entity_id', ['in' => [1]]])
        ->and(array_column($calls->orderFilters, 0))->not->toContain('increment_id');
});

it('skips an order the load returns that the API did not ship', function () {
    $editedCopy = Mockery::mock(Order::class);
    $editedCopy->shouldReceive('getId')->andReturn(2);
    $editedCopy->shouldReceive('getIncrementId')->andReturn('100000001-1');
    $editedCopy->shouldNotReceive('setData');

    [$calls] = runOrderV1BarcodeUpdate(
        [['increment_id' => '100000001', 'entity_id' => '1', 'store_id' => '1']],
        ['KEY_A' => new OrderCollection([shippedApiOrder('100000001', '3SMYPA123')])],
        [],
        null,
        [$editedCopy]
    );

    expect($calls->orderRow)->toBe(['track_number' => json_encode(['3SMYPA123'])]);
});
