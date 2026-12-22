<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * Pins that setMagentoTrack() counts a track of any carrier as "the shipment has a track".
 */

/**
 * Shipment 7, whose only track belongs to another carrier: it has a track, but no MyParcel track.
 *
 * @param callable(array $shipments, array $services): MagentoCollection $collectionOver
 * @return array{0: MagentoCollection, 1: object} the collection and a counter of new tracks
 */
function collectionWithForeignTrack(callable $collectionOver): array
{
    $created = new class {
        public int $tracks = 0;
    };

    $shipmentTracks = shipmentTracksWith([], static function () use ($created) {
        $created->tracks++;

        return recordingTrack([]);
    });
    $shipmentTracks->shouldReceive('getShipmentIdsWithAnyTrack')->with([7])->andReturn([7 => true]);

    $collection = $collectionOver([createShipment(['getId' => 7, 'getEntityId' => 7])], [ShipmentTracks::class => $shipmentTracks]);
    $collection->setOption('create_track_if_one_already_exist', false);

    return [$collection, $created];
}

it('adds no MyParcel track to an order shipment that has another carrier\'s track', function () {
    [$collection, $created] = collectionWithForeignTrack('orderCollectionOver');

    $collection->setMagentoTrack();

    expect($created->tracks)->toBe(0);
});

it('adds no MyParcel track to a shipment that has another carrier\'s track', function () {
    [$collection, $created] = collectionWithForeignTrack('shipmentCollectionOver');

    $collection->setMagentoTrack();

    expect($created->tracks)->toBe(0);
});

it('adds a MyParcel track to a shipment without a track', function () {
    $created        = 0;
    $shipmentTracks = shipmentTracksWith([], static function () use (&$created) {
        $created++;

        return recordingTrack(['save' => static fn() => null]);
    });

    $collection = orderCollectionOver([createShipment(['getId' => 7, 'getEntityId' => 7])], [ShipmentTracks::class => $shipmentTracks]);
    $collection->setOption('create_track_if_one_already_exist', false);
    // One label: the order stores no labelAmount, and DefaultOptions reads Config through the singleton.
    mockLoggerFacade([\MyParcelNL\Magento\Service\Config::class => createConfig()]);
    $collection->setMagentoTrack();

    expect($created)->toBe(1);
});

it('adds a track for each label of the order\'s label amount, from the order grid and the shipment grid', function (string $collectionOver) {
    $created        = 0;
    $shipmentTracks = shipmentTracksWith([], static function () use (&$created) {
        $created++;

        return recordingTrack(['save' => static fn() => null]);
    });
    $order    = createOrder(['deliveryOptions' => json_encode(['carrier' => 'postnl', 'deliveryType' => 'standard', 'labelAmount' => 3])]);
    $shipment = createShipment(['getId' => 7, 'getEntityId' => 7, 'getOrder' => $order]);

    $collection = $collectionOver([$shipment], [ShipmentTracks::class => $shipmentTracks]);
    $collection->setOption('create_track_if_one_already_exist', false);
    mockLoggerFacade([\MyParcelNL\Magento\Service\Config::class => createConfig()]);
    $collection->setMagentoTrack();

    expect($created)->toBe(3);
})->with(['orderCollectionOver', 'shipmentCollectionOver']);
