<?php

declare(strict_types=1);

use Magento\Framework\DataObject;
use Magento\Sales\Api\ShipmentTrackRepositoryInterface;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\Order\Shipment\TrackFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Track\Collection as TrackCollection;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * @param DataObject[] $rows
 * @param array<int,array> $filters out: every addAttributeToFilter() call
 */
function shipmentTracksOver(array $rows, ?array &$filters = null, ?TrackFactory $trackFactory = null): ShipmentTracks
{
    $filters = [];

    $factory = Mockery::mock(CollectionFactory::class);
    $factory->shouldReceive('create')->andReturnUsing(static function () use ($rows, &$filters) {
        $collection = Mockery::mock(TrackCollection::class);
        $collection->shouldReceive('addAttributeToFilter')->andReturnUsing(static function (...$arguments) use ($collection, &$filters) {
            $filters[] = $arguments;

            return $collection;
        });
        $collection->shouldReceive('addFieldToSelect', 'setResetItemsDataChanged')->andReturnSelf();
        $collection->shouldReceive('getItems')->andReturn($rows);

        return $collection;
    });

    return new ShipmentTracks(
        $factory,
        $trackFactory ?? Mockery::mock(TrackFactory::class),
        Mockery::mock(ShipmentTrackRepositoryInterface::class)
    );
}

it('groups the MyParcel tracks by shipment id, and filters on our carrier', function () {
    $rows = [
        new DataObject(['parent_id' => 7, 'track_number' => 'A']),
        new DataObject(['parent_id' => 7, 'track_number' => 'B']),
        new DataObject(['parent_id' => 8, 'track_number' => 'C']),
    ];

    $tracks = shipmentTracksOver($rows, $filters)->getMyParcelTracksByShipmentId([7, 8]);

    expect(array_map('count', $tracks))->toBe([7 => 2, 8 => 1])
        ->and($filters)->toContain(['parent_id', ['in' => [7, 8]]])
        ->and($filters)->toContain(['carrier_code', 'myparcel']);
});

it('names every shipment with a track of any carrier, without a carrier filter', function () {
    $rows = [new DataObject(['parent_id' => 7]), new DataObject(['parent_id' => 7]), new DataObject(['parent_id' => 9])];

    expect(shipmentTracksOver($rows, $filters)->getShipmentIdsWithAnyTrack([7, 8, 9]))->toBe([7 => true, 9 => true])
        ->and($filters)->toBe([['parent_id', ['in' => [7, 8, 9]]]]);
});

it('asks nothing for no shipments', function () {
    $factory = Mockery::mock(CollectionFactory::class);
    $factory->shouldNotReceive('create');
    $tracks = new ShipmentTracks($factory, Mockery::mock(TrackFactory::class), Mockery::mock(ShipmentTrackRepositoryInterface::class));

    expect($tracks->getMyParcelTracksByShipmentId([]))->toBe([])
        ->and($tracks->getShipmentIdsWithAnyTrack([]))->toBe([]);
});

it('gives a new track the order id and the parent id that TrackRepository::save() checks', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('setShipment', 'setCarrierCode', 'setTitle', 'setQty', 'setTrackNumber')->andReturnSelf();
    $track->shouldReceive('setOrderId')->with(1)->once()->andReturnSelf();
    $track->shouldReceive('setParentId')->with(123)->once()->andReturnSelf();

    $trackFactory = Mockery::mock(TrackFactory::class);
    $trackFactory->shouldReceive('create')->andReturn($track);

    expect(shipmentTracksOver([], $filters, $trackFactory)->createTrack(createShipment(['getId' => 123, 'getOrderId' => 1, 'getTotalQty' => 1.0])))
        ->toBe($track);
});
