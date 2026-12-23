<?php

declare(strict_types=1);

use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1BarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Runs the cron once.
 *
 * @return string[] the steps the cron took, in order: 'orderV1', 'load' and 'poll'
 */
function runCron(): array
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

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    // The ids come from getData(), so the database gives strings.
    $orderSelection->shouldReceive('getOrderIdsToPoll')->andReturn(['7']);
    $orderSelection->shouldReceive('loadRecentOrders')->with($collection, ['7'])->once()->andReturnUsing(
        static function () use ($steps): void {
            $steps[] = 'load';
        }
    );

    $orderV1BarcodeUpdate = Mockery::mock(OrderV1BarcodeUpdate::class);
    $orderV1BarcodeUpdate->shouldReceive('update')->with($collection)->andReturnUsing(
        static function () use ($steps): void {
            $steps[] = 'orderV1';
        }
    );

    (new UpdateStatus($orderSelection, $orderV1BarcodeUpdate, $collectionFactory))->execute();

    return $steps->getArrayCopy();
}

it('runs the barcode pass and the status poll on every tick, whatever the accounts export', function () {
    // An account that moved off order v1 still has Order v1 orders awaiting a barcode, and an Order v1 order
    // needs the poll after its barcode pass, or its myparcel_status stays where that pass left it.
    // The barcode pass goes first: loadRecentOrders() replaces the orders it loaded into the shared collection.
    expect(runCron())->toBe(['orderV1', 'load', 'poll']);
});
