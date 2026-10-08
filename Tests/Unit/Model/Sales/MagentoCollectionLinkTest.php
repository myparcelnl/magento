<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Sales\MagentoShipmentCollection;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

it('stores the consumer portal link the API returned', function () {
    [$collection, $saved] = collectionRefreshing(4242, [
        4242 => apiShipment(4242, '3SMYPA123', 'https://myparcel.me/track-trace/3SMYPA123/1234AB/NL'),
    ]);

    $collection->updateMagentoTrack();

    expect($saved->data['myparcel_tracktrace_url'])->toBe('https://myparcel.me/track-trace/3SMYPA123/1234AB/NL')
        ->and($saved->numbers)->toBe(['3SMYPA123'])
        ->and($saved->data['myparcel_status'])->toBe('3');
});

it('does not blank a stored link when the response carries none', function () {
    // A concept has no link yet, and the spec allows an empty string where a uri belongs.
    [$collection, $saved] = collectionRefreshing(4242, [4242 => apiShipment(4242, '3SMYPA123', null)]);

    $collection->updateMagentoTrack();

    expect($saved->data)->not->toHaveKey('myparcel_tracktrace_url');
});

it('does not blank a stored link on an empty string', function () {
    [$collection, $saved] = collectionRefreshing(4242, [4242 => apiShipment(4242, '3SMYPA123', '')]);

    $collection->updateMagentoTrack();

    expect($saved->data)->not->toHaveKey('myparcel_tracktrace_url');
});

it('leaves a track the response said nothing about untouched', function () {
    // This is the shape a PPS track has before its shipment id is stored: nothing to refresh by.
    [$collection, $saved] = collectionRefreshing(0, []);

    $collection->updateMagentoTrack();

    expect($saved->saves)->toBe(0)
        ->and($saved->data)->toBe([])
        ->and($saved->numbers)->toBe([]);
});

it('reads the tracks once per pass, and hands every caller the same objects', function () {
    // updateMagentoTrack() reads the shipment id that setFulfilmentTrackData() wrote back off these
    // objects, so fresh instances lose it unless every writer saves first.
    $track      = recordingTrack([], ['getParentId' => 7, 'getData' => 0]);
    $shipment   = createShipment(['getId' => 7, 'getEntityId' => 7]);
    $loads      = 0;
    $collection = orderCollectionOver(
        [$shipment],
        [ShipmentTracks::class => shipmentTracksWith([7 => [$track]], null, $reads)],
        [MagentoShipmentCollection::PATH_MODEL_SHIPMENT_COLLECTION => static function () use ($shipment, &$loads) {
            $loads++;

            return shipmentCollectionOf([$shipment]);
        }]
    );

    $collection->getExportedShipmentIds();
    $collection->getMyparcelConsignmentIdsByApiKey();

    expect($reads)->toBe(1)
        ->and($loads)->toBe(1);
});

it('reads again once a row has been added, which the memo cannot describe', function () {
    $shipment       = createShipment(['getId' => 7, 'getEntityId' => 7, 'getTotalQty' => 1, 'getOrderId' => 3]);
    $shipmentTracks = shipmentTracksWith([], static fn() => recordingTrack(['save' => static fn() => null]), $reads);
    $collection     = orderCollectionOver([$shipment], [ShipmentTracks::class => $shipmentTracks]);
    // One label: the order stores no labelAmount, and DefaultOptions reads Config through the singleton.
    mockLoggerFacade([\MyParcelNL\Magento\Service\Config::class => createConfig()]);

    $collection->getExportedShipmentIds();
    $collection->setMagentoTrack();
    $collection->getExportedShipmentIds();

    expect($reads)->toBe(2);
});

it('reads the tracks of every shipment in one read rather than one per shipment', function () {
    $shipmentTracks = shipmentTracksWith([]);
    $shipmentTracks->shouldReceive('getMyParcelTracksByShipmentId')->with([7, 8, 9])->once()->andReturn([]);

    $collection = orderCollectionOver(
        [
            createShipment(['getId' => 7, 'getEntityId' => 7]),
            createShipment(['getId' => 8, 'getEntityId' => 8]),
            createShipment(['getId' => 9, 'getEntityId' => 9]),
        ],
        [ShipmentTracks::class => $shipmentTracks]
    );

    expect($collection->getExportedShipmentIds())->toBe([]);
});

it('does not save a track the refresh left unchanged', function () {
    // AbstractDb::save() opens and commits a transaction before it notices an unmodified model.
    [$collection, $saved] = collectionRefreshing(
        4242,
        [4242 => apiShipment(4242, '3SMYPA123', null)],
        false
    );

    $collection->updateMagentoTrack();

    expect($saved->saves)->toBe(0);
});

it('saves a track the refresh did change', function () {
    [$collection, $saved] = collectionRefreshing(4242, [4242 => apiShipment(4242, '3SMYPA123', null)]);

    $collection->updateMagentoTrack();

    expect($saved->saves)->toBe(1);
});
