<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\OrderGridExport;

/**
 * @param array<int, bool>   $orderV1ByStore the selected orders' stores and whether each account has order v1
 * @param StoredAccount|null $storedAccount  a real one to test the decision too; a mock of $orderV1ByStore when null
 */
function buildOrderGridExport(array $orderV1ByStore, ?StoredAccount $storedAccount = null): OrderGridExport
{
    $orders = Mockery::mock(OrderCollection::class);
    $orders->shouldReceive('addAttributeToFilter')->once()->with('entity_id', ['in' => ['1', '2']]);
    $orders->shouldReceive('getColumnValues')->with('store_id')->andReturn(array_map('strval', array_keys($orderV1ByStore)));

    $orderCollectionFactory = Mockery::mock(OrderCollectionFactory::class);
    $orderCollectionFactory->shouldReceive('create')->andReturn($orders);

    if (null === $storedAccount) {
        $storedAccount = Mockery::mock(StoredAccount::class);
        $storedAccount->shouldReceive('hasOrderV1ForExport')->andReturnUsing(
            static fn(int $storeId): bool => $orderV1ByStore[$storeId]
        );
    }

    return new OrderGridExport($storedAccount, $orderCollectionFactory);
}

/** A collection in shipments mode whose selected orders have a shipment, for this request type. */
function createShipmentsModeCollection(string $requestType): MagentoOrderCollection
{
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldNotReceive('exportAsOrderV1');
    $collection->shouldReceive('setNewMagentoShipment')->once()->ordered()->with(false)->andReturnSelf();
    $collection->shouldReceive('reload')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('hasShipment')->once()->ordered()->andReturnTrue();
    $collection->shouldReceive('setMagentoTrack')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('setNewMyParcelTracks')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('createMyParcelConcepts')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('updateMagentoTrack')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('getOption')->with('request_type')->andReturn($requestType);

    return $collection;
}

it('reads the request options, then sends whole orders for order v1 accounts and makes no shipments or concepts', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->with(Mockery::type(OrderCollection::class))->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('exportAsOrderV1')->once()->ordered()->andReturnSelf();
    $collection->shouldNotReceive('setNewMagentoShipment', 'createMyParcelConcepts');

    expect(buildOrderGridExport([1 => true, 2 => true])->export($collection, ['1', '2']))->toBeFalse();
});

it('makes the shipments and concepts for accounts without order v1, and asks for the labels', function () {
    $collection = createShipmentsModeCollection('download');

    expect(buildOrderGridExport([1 => false])->export($collection, ['1', '2']))->toBeTrue();
});

it('asks for no labels after a concept request', function () {
    $collection = createShipmentsModeCollection(Config::REQUEST_TYPE_CONCEPT);

    expect(buildOrderGridExport([1 => false])->export($collection, ['1', '2']))->toBeFalse();
});

it('refuses a selection that mixes order v1 accounts and others, and exports nothing', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldNotReceive('setOptionsFromParameters', 'exportAsOrderV1');

    expect(fn() => buildOrderGridExport([1 => true, 2 => false])->export($collection, ['1', '2']))
        ->toThrow(LocalizedException::class, OrderGridExport::ERROR_MIXED_ORDER_V1);
});

it('refuses selected orders without a shipment, and makes no concepts', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection', 'setOptionsFromParameters', 'setNewMagentoShipment', 'reload')->andReturnSelf();
    $collection->shouldReceive('hasShipment')->andReturnFalse();
    $collection->shouldNotReceive('createMyParcelConcepts');

    expect(fn () => buildOrderGridExport([1 => false])->export($collection, ['1', '2']))
        ->toThrow(LocalizedException::class, MagentoCollection::ERROR_ORDER_HAS_NO_SHIPMENT);
});

it('refuses the export with the import error when an account has no stored features', function () {
    stubAccountSettingsReader([
        settingsPathFor('v1-key')      => accountSettingsRow([], [
            'account'  => ['id' => 7, 'proposition_id' => 1],
            'features' => ['LEGACY_ORDER_MANAGEMENT'],
        ]),
        settingsPathFor('old-row-key') => accountSettingsRow([], ['account' => ['id' => 6, 'proposition_id' => 1]]),
    ]);

    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldNotReceive('setOptionsFromParameters', 'exportAsOrderV1');

    $export = buildOrderGridExport([1 => true, 2 => false], storedAccountForStores([1 => 'v1-key', 2 => 'old-row-key']));

    expect(fn() => $export->export($collection, ['1', '2']))
        ->toThrow(LocalizedException::class, StoredAccount::ERROR_FEATURES_UNKNOWN);
});
