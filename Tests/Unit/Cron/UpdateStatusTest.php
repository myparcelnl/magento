<?php

declare(strict_types=1);

use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\TrackTrace\PpsBarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Runs the cron once.
 *
 * @return object the recorder: whether the PPS pass ran, and whether updateMagentoTrack() was reached
 */
function runCron(): object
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

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    $orderSelection->shouldReceive('getOrderIdsToPoll')->andReturn([7]);
    $orderSelection->shouldReceive('loadRecentOrders')->with($collection, [7])->once();

    $ppsBarcodeUpdate = Mockery::mock(PpsBarcodeUpdate::class);
    $ppsBarcodeUpdate->shouldReceive('update')->with($collection)->andReturnUsing(
        static function () use ($reached): void {
            $reached->ppsUpdated = true;
        }
    );

    (new UpdateStatus($orderSelection, $ppsBarcodeUpdate, $collectionFactory))->execute();

    return $reached;
}

it('runs the barcode pass and the status poll on every tick, whatever the accounts export', function () {
    // An account that moved off order v1 still has Order v1 orders awaiting a barcode, and an Order v1 order
    // needs the poll after its barcode pass, or its myparcel_status stays where that pass left it.
    $reached = runCron();

    expect($reached->ppsUpdated)->toBeTrue()
        ->and($reached->polled)->toBeTrue();
});
