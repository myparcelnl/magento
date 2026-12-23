<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * The track memo is keyed by shipment id, so a collection handed a second set of orders answers the
 * new ones with the old ones' rows unless the setter clears it. The status cron does exactly that:
 * the Order v1 pass runs first, then the status poll replaces the collection on the same object.
 */

it('forgets the tracks it read when the order collection is replaced', function () {
    $shipment   = createShipment(['getId' => 7, 'getEntityId' => 7]);
    $collection = orderCollectionOver([$shipment], [ShipmentTracks::class => shipmentTracksWith([], null, $reads)]);

    $collection->getExportedShipmentIds();
    $collection->getExportedShipmentIds();
    $collection->setOrderCollection([]);
    $collection->getExportedShipmentIds();

    expect($reads)->toBe(2);
});

it('forgets the tracks it read when the shipment collection is replaced', function () {
    $shipment   = createShipment(['getId' => 7, 'getEntityId' => 7]);
    $collection = shipmentCollectionOver([$shipment], [ShipmentTracks::class => shipmentTracksWith([], null, $reads)]);

    $collection->getExportedShipmentIds();
    $collection->getExportedShipmentIds();
    $collection->setShipmentCollection(shipmentCollectionOf([$shipment]));
    $collection->getExportedShipmentIds();

    expect($reads)->toBe(2);
});
