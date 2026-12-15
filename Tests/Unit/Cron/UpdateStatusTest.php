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
 * @return string[] the steps the cron took, in order: 'pps', 'load' and 'poll'
 */
function runCronInMode(string $exportMode): array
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

    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getExportMode')->andReturn($exportMode);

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

    (new UpdateStatus($config, $orderSelection, $ppsBarcodeUpdate, $collectionFactory))->execute();

    return $steps->getArrayCopy();
}

it('polls shipment statuses in shipments mode, without the PPS pass', function () {
    expect(runCronInMode('shipments'))->toBe(['load', 'poll']);
});

it('polls shipment statuses in PPS mode as well', function () {
    // PPS acquires barcodes and drops an order the moment it has one, so without this pass a PPS
    // order's myparcel_status stays at whatever its barcode pass wrote, for good. The PPS pass goes
    // first: loadRecentOrders() replaces the orders it loaded into the shared collection.
    expect(runCronInMode(Config::EXPORT_MODE_PPS))->toBe(['pps', 'load', 'poll']);
});
