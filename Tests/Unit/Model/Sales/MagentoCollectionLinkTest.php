<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Sales\MagentoShipmentCollection;
use MyParcelNL\Magento\Service\Export\ReturnLabelMails;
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
    // This is the shape an Order v1 track has before its shipment id is stored: nothing to refresh by.
    [$collection, $saved] = collectionRefreshing(0, []);

    $collection->updateMagentoTrack();

    expect($saved->saves)->toBe(0)
        ->and($saved->data)->toBe([])
        ->and($saved->numbers)->toBe([]);
});

it('reads the tracks once until a track write, and hands every caller the same objects', function () {
    // The export service stores a new shipment id on these objects in place, so a fresh instance
    // per caller loses it.
    $reads          = 0;
    $loads          = 0;
    $handedOver     = [];
    $shipment       = createShipment(['getId' => 7, 'getEntityId' => 7]);
    $shipmentTracks = shipmentTracksWith([]);
    $shipmentTracks->shouldReceive('getMyParcelTracksByShipmentId')->andReturnUsing(static function () use (&$reads): array {
        $reads++;

        // A new object on every read, as a real query gives.
        return [7 => [recordingTrack([], ['getParentId' => 7, 'getData' => 0])]];
    });
    $returnLabelMails = Mockery::mock(ReturnLabelMails::class);
    $returnLabelMails->shouldReceive('send')->andReturnUsing(static function (array $idsByApiKey, array $tracks) use (&$handedOver): bool {
        $handedOver[] = $tracks;

        return true;
    });
    $collection = orderCollectionOver(
        [$shipment],
        [ShipmentTracks::class => $shipmentTracks, ReturnLabelMails::class => $returnLabelMails],
        [MagentoShipmentCollection::PATH_MODEL_SHIPMENT_COLLECTION => static function () use ($shipment, &$loads) {
            $loads++;

            return shipmentCollectionOf([$shipment]);
        }]
    );

    $collection->getExportedShipmentIds();
    $collection->sendReturnLabelMails();
    $collection->sendReturnLabelMails();

    expect($handedOver[0][7][0])->toBe($handedOver[1][7][0])
        ->and($reads)->toBe(1)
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
