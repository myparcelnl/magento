<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Model\Shipment\BuiltShipment;
use MyParcelNL\Magento\Service\Export\ExportErrorRecorder;
use MyParcelNL\Magento\Service\Export\ExportReport;
use MyParcelNL\Magento\Service\Export\ShipmentBuilder;
use MyParcelNL\Magento\Service\Export\ShipmentBuilderFactory;
use MyParcelNL\Magento\Service\Export\ShipmentExportService;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * The grid export stores a build failure and the API's answer on the order, through ExportErrorRecorder.
 *
 * @param callable(\Magento\Sales\Model\Order\Shipment\Track): BuiltShipment $build
 * @return array{0: MagentoCollection, 1: object, 2: \Magento\Sales\Model\Order} the collection, the recorder spy, the order
 */
function gridExportWith(callable $build, ?ExportReport $report = null): array
{
    $order    = createOrder(['getIncrementId' => '100000007']);
    $shipment = createShipment(['getId' => 7, 'getEntityId' => 7, 'getOrderId' => 3, 'getOrder' => $order]);
    $track    = recordingTrack([], [
        'getShipment' => $shipment,
        'getData'     => static fn(?string $key) => 'parent_id' === $key ? 7 : null,
    ]);

    $builder = Mockery::mock(ShipmentBuilder::class);
    $builder->shouldReceive('build')->andReturnUsing(static fn($track) => $build($track));

    $builderFactory = Mockery::mock(ShipmentBuilderFactory::class);
    $builderFactory->shouldReceive('create')->with(['order' => $order])->andReturn($builder);

    $exportService = Mockery::mock(ShipmentExportService::class);
    $exportService->shouldReceive('createConcepts')->andReturn($report ?? new ExportReport());

    $recorder   = Mockery::spy(ExportErrorRecorder::class);
    $collection = orderCollectionOver([$shipment], [
        ShipmentTracks::class         => shipmentTracksWith([7 => [$track]]),
        ShipmentBuilderFactory::class => $builderFactory,
        ShipmentExportService::class  => $exportService,
        ExportErrorRecorder::class    => $recorder,
    ]);

    return [$collection, $recorder, $order];
}

it('stores the build failure on the order and sends nothing', function () {
    [$collection, $recorder, $order] = gridExportWith(static function (): BuiltShipment {
        throw new RuntimeException('Weight is missing');
    });

    $collection->setNewMyParcelTracks()->createMyParcelConcepts();

    $recorder->shouldHaveReceived('write')->once()->with($order, 'Weight is missing');
    $recorder->shouldNotHaveReceived('record');
});

it('records the answer of the API for the shipments it built', function () {
    $built  = Mockery::mock(BuiltShipment::class);
    $report = new ExportReport();
    [$collection, $recorder] = gridExportWith(static fn(): BuiltShipment => $built, $report);

    $collection->setNewMyParcelTracks()->createMyParcelConcepts();

    $recorder->shouldNotHaveReceived('write');
    $recorder->shouldHaveReceived('record')->once()->with($report, [$built]);
});
