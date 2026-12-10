<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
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

it('reads the request options before an Order v1 export, as the shipment branch does', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->with(Mockery::type(OrderCollection::class))->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('exportAsOrderV1')->once()->ordered()->andReturnSelf();

    expect(buildOrderGridExport([1 => true, 2 => true])->export($collection, ['1', '2']))->toBeTrue();
});

it('leaves the shipments to the caller for accounts without order v1, with the options already read', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->andReturnSelf();
    $collection->shouldNotReceive('exportAsOrderV1');

    expect(buildOrderGridExport([1 => false])->export($collection, ['1', '2']))->toBeFalse();
});

it('refuses a selection that mixes order v1 accounts and others, and exports nothing', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldNotReceive('setOptionsFromParameters', 'exportAsOrderV1');

    expect(fn() => buildOrderGridExport([1 => true, 2 => false])->export($collection, ['1', '2']))
        ->toThrow(LocalizedException::class, OrderGridExport::ERROR_MIXED_ORDER_V1);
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
