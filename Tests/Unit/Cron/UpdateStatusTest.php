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
 * @return object the recorder: whether the PPS pass ran, and whether updateMagentoTrack() was reached
 */
function runCronInMode(bool $orderV1): object
{
    $reached = new class {
        public bool $ppsUpdated = false;
        public bool $polled     = false;
    };

    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('updateMagentoTrack')->andReturnUsing(
        static function () use ($collection, $reached) {
            $reached->polled = true;

            return $collection;
        }
    );

    $collectionFactory = Mockery::mock(MagentoOrderCollectionFactory::class);
    $collectionFactory->shouldReceive('create')->andReturn($collection);

    $storedAccount = Mockery::mock(StoredAccount::class);
    $storedAccount->shouldReceive('orderV1ByStore')->andReturn([1 => $orderV1]);

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    $orderSelection->shouldReceive('getOrderIdsToPoll')->andReturn([7]);
    $orderSelection->shouldReceive('loadRecentOrders')->with($collection, [7])->once();

    $ppsBarcodeUpdate = Mockery::mock(PpsBarcodeUpdate::class);
    $ppsBarcodeUpdate->shouldReceive('update')->with($collection)->andReturnUsing(
        static function () use ($reached): void {
            $reached->ppsUpdated = true;
        }
    );

    (new UpdateStatus($storedAccount, $orderSelection, $ppsBarcodeUpdate, $collectionFactory))->execute();

    return $reached;
}

it('polls shipment statuses without the PPS pass when no account has order v1', function () {
    $reached = runCronInMode(false);

    expect($reached->polled)->toBeTrue()
        ->and($reached->ppsUpdated)->toBeFalse();
});

it('polls shipment statuses as well when an account has order v1', function () {
    // PPS acquires barcodes and drops an order the moment it has one, so without this pass a PPS
    // order's myparcel_status stays at whatever its barcode pass wrote, for good.
    $reached = runCronInMode(true);

    expect($reached->polled)->toBeTrue()
        ->and($reached->ppsUpdated)->toBeTrue();
});
