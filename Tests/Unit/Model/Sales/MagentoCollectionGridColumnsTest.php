<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Export\ShipmentExportService;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * The track refresh hands the page's order ids to OrderGridColumns once, distinct, without loading
 * an order.
 */
it('writes the grid columns once per distinct order of the page', function () {
    $gridColumns = Mockery::mock(OrderGridColumns::class);
    $gridColumns->shouldReceive('writeFor')->once()->with([7, 9])->andReturn(2);

    $exportService = Mockery::mock(ShipmentExportService::class);
    $exportService->shouldReceive('fetchLatest')->andReturn([]);

    $collection = orderCollectionOver(
        [
            createShipment(['getId' => 1, 'getOrderId' => 7]),
            createShipment(['getId' => 2, 'getOrderId' => 7]),
            createShipment(['getId' => 3, 'getOrderId' => 9]),
        ],
        [
            OrderGridColumns::class      => $gridColumns,
            ShipmentExportService::class => $exportService,
            ShipmentTracks::class        => shipmentTracksWith([]),
        ]
    );

    $collection->updateMagentoTrack();
});
