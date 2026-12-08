<?php

declare(strict_types=1);

use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\TrackTrace\PpsBarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Runs the cron in one export mode.
 *
 * @return object the recorder: whether the PPS pass ran, and whether updateMagentoTrack() was reached
 */
function runCronInMode(string $exportMode): object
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
    // One collection per run.
    $collectionFactory->shouldReceive('create')->once()->andReturn($collection);

    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getExportMode')->andReturn($exportMode);

    $orderSelection = Mockery::mock(StatusOrderSelection::class);
    // The ids come from getData(), so the database gives strings.
    $orderSelection->shouldReceive('getOrderIdsToPoll')->andReturn(['7']);
    $orderSelection->shouldReceive('loadRecentOrders')->with($collection, ['7'])->once();

    $ppsBarcodeUpdate = Mockery::mock(PpsBarcodeUpdate::class);
    $ppsBarcodeUpdate->shouldReceive('update')->with($collection)->andReturnUsing(
        static function () use ($reached): void {
            $reached->ppsUpdated = true;
        }
    );

    (new UpdateStatus($config, $orderSelection, $ppsBarcodeUpdate, $collectionFactory))->execute();

    return $reached;
}

it('polls shipment statuses in shipments mode, without the PPS pass', function () {
    $reached = runCronInMode('shipments');

    expect($reached->polled)->toBeTrue()
        ->and($reached->ppsUpdated)->toBeFalse();
});

it('polls shipment statuses in PPS mode as well', function () {
    // PPS acquires barcodes and drops an order the moment it has one, so without this pass a PPS
    // order's myparcel_status stays at whatever its barcode pass wrote, for good.
    $reached = runCronInMode(Config::EXPORT_MODE_PPS);

    expect($reached->polled)->toBeTrue()
        ->and($reached->ppsUpdated)->toBeTrue();
});
