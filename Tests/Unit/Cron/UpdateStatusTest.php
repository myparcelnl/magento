<?php

declare(strict_types=1);

use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\TrackTrace\PpsBarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Runs the cron for a store whose account has order v1, or not.
 *
 * @return string[] the steps the cron took, in order: 'pps', 'load' and 'poll'
 */
function runCronInMode(bool $orderV1): array
{
    $steps = new ArrayObject();

    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('updateMagentoTrack')->andReturnUsing(
        static function () use ($collection, $steps) {
            $steps[] = 'poll';

            return $collection;
        }
    );

    $collectionFactory = Mockery::mock(MagentoOrderCollectionFactory::class);
    // One collection per run.
    $collectionFactory->shouldReceive('create')->once()->andReturn($collection);

    $storedAccount = Mockery::mock(StoredAccount::class);
    $storedAccount->shouldReceive('orderV1ByStore')->andReturn([1 => $orderV1]);

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    // The ids come from getData(), so the database gives strings.
    $orderSelection->shouldReceive('getOrderIdsToPoll')->andReturn(['7']);
    $orderSelection->shouldReceive('loadRecentOrders')->with($collection, ['7'])->once()->andReturnUsing(
        static function () use ($steps): void {
            $steps[] = 'load';
        }
    );

    $ppsBarcodeUpdate = Mockery::mock(PpsBarcodeUpdate::class);
    $ppsBarcodeUpdate->shouldReceive('update')->with($collection)->andReturnUsing(
        static function () use ($steps): void {
            $steps[] = 'pps';
        }
    );

    (new UpdateStatus($storedAccount, $orderSelection, $ppsBarcodeUpdate, $collectionFactory))->execute();

    return $steps->getArrayCopy();
}

it('polls shipment statuses without the PPS pass when no account has order v1', function () {
    expect(runCronInMode(false))->toBe(['load', 'poll']);
});

it('polls shipment statuses as well when an account has order v1', function () {
    // PPS acquires barcodes and drops an order the moment it has one, so without this pass a PPS
    // order's myparcel_status stays at whatever its barcode pass wrote, for good. The PPS pass goes
    // first: loadRecentOrders() replaces the orders it loaded into the shared collection.
    expect(runCronInMode(true))->toBe(['pps', 'load', 'poll']);
});
