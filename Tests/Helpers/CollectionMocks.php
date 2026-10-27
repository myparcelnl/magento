<?php

declare(strict_types=1);

use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Collection as ShipmentCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoShipmentCollection;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * The ObjectManager the collections take in their constructor. get() answers from $services,
 * else with a bare mock; create() answers from $created, an object or a callable.
 *
 * @param array<string,object>          $services by class name
 * @param array<string,object|callable> $created  by the class name the collection passes to create()
 */
function collectionObjectManager(array $services = [], array $created = []): ObjectManagerInterface
{
    $moduleManager = Mockery::mock(Manager::class);
    $moduleManager->shouldReceive('isEnabled')->andReturn(false);
    $services += [Manager::class => $moduleManager];

    $messageManager = $services[ManagerInterface::class] ?? Mockery::mock(ManagerInterface::class)->shouldIgnoreMissing();

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->andReturnUsing(static function (string $class) use (&$services) {
        return $services[$class] ??= Mockery::mock($class);
    });
    $objectManager->shouldReceive('create')->andReturnUsing(static function (string $class, array $arguments = []) use ($created, $messageManager) {
        if ('\\' . ManagerInterface::class === $class) {
            return $messageManager;
        }

        if (! array_key_exists($class, $created)) {
            throw new LogicException("The test gave nothing for create($class)");
        }

        return is_callable($created[$class]) ? $created[$class]($arguments) : $created[$class];
    });

    return $objectManager;
}

/**
 * A real MagentoOrderCollection over these Magento shipments and $orders.
 *
 * Without a ShipmentApiProvider or OrderGridColumns in $services, apiKeyForStoreOrNull() gives 'key'
 * and the grid write does nothing. An exportAsOrderV1() test must stub apiKeyForStore() itself.
 *
 * @param \Magento\Sales\Model\Order\Shipment[] $shipments
 * @param array<string,object>                  $services
 * @param array<string,object|callable>         $created
 * @param \Magento\Sales\Model\Order[]          $orders   the orders it holds; empty when the test needs none
 */
function orderCollectionOver(array $shipments, array $services = [], array $created = [], array $orders = []): MagentoOrderCollection
{
    $created += [MagentoShipmentCollection::PATH_MODEL_SHIPMENT_COLLECTION => static fn() => shipmentCollectionOf($shipments)];

    $collection = new MagentoOrderCollection(collectionObjectManager($services + defaultCollectionServices(), $created));
    $collection->setOrderCollection($orders);

    return $collection;
}

/**
 * A real MagentoShipmentCollection over these Magento shipments.
 *
 * @param \Magento\Sales\Model\Order\Shipment[] $shipments
 * @param array<string,object>                  $services
 */
function shipmentCollectionOver(array $shipments, array $services = []): MagentoShipmentCollection
{
    $collection = new MagentoShipmentCollection(collectionObjectManager($services + defaultCollectionServices()));

    return $collection->setShipmentCollection(shipmentCollectionOf($shipments));
}

/** @return array<string,object> */
function defaultCollectionServices(): array
{
    $apiProvider = Mockery::mock(ShipmentApiProvider::class);
    $apiProvider->shouldReceive('apiKeyForStoreOrNull')->andReturn('key')->byDefault();

    $gridColumns = Mockery::mock(OrderGridColumns::class);
    $gridColumns->shouldReceive('writeFor')->byDefault();

    return [ShipmentApiProvider::class => $apiProvider, OrderGridColumns::class => $gridColumns];
}

/**
 * A Magento shipment collection over a fixed list. IteratorAggregate is named explicitly: the
 * bootstrap stubs uninstalled Magento classes as empty ones, so a mock alone would iterate nothing.
 *
 * @param \Magento\Sales\Model\Order\Shipment[] $shipmentList
 * @return ShipmentCollection|Mockery\MockInterface
 */
function shipmentCollectionOf(array $shipmentList): ShipmentCollection
{
    $shipments = Mockery::mock(ShipmentCollection::class . ', IteratorAggregate');
    $shipments->shouldReceive('getIterator')->andReturnUsing(static fn() => new ArrayIterator($shipmentList));
    $shipments->shouldReceive('addAttributeToFilter', 'save')->andReturnSelf();
    $shipments->shouldReceive('getItemById')->andReturnUsing(static function ($shipmentId) use ($shipmentList) {
        foreach ($shipmentList as $shipment) {
            if ((int) $shipment->getId() === (int) $shipmentId) {
                return $shipment;
            }
        }

        return null;
    });

    return $shipments;
}

/**
 * A ShipmentTracks that answers every read with $tracksByShipmentId and saves through the track
 * itself, so a recordingTrack() sees its save.
 *
 * @param array<int,Track[]> $tracksByShipmentId
 * @param callable|null      $createTrack gets the Magento shipment, returns the new track
 * @param int|null           $reads out: how often the MyParcel tracks were read
 * @return ShipmentTracks|Mockery\MockInterface
 */
function shipmentTracksWith(array $tracksByShipmentId, ?callable $createTrack = null, ?int &$reads = null): ShipmentTracks
{
    $reads = 0;

    $shipmentTracks = Mockery::mock(ShipmentTracks::class);
    $shipmentTracks->shouldReceive('getMyParcelTracksByShipmentId')->andReturnUsing(
        static function () use ($tracksByShipmentId, &$reads): array {
            $reads++;

            return $tracksByShipmentId;
        }
    )->byDefault();
    $shipmentTracks->shouldReceive('getShipmentIdsWithAnyTrack')->andReturnUsing(
        static fn() => array_map(static fn() => true, array_filter($tracksByShipmentId))
    )->byDefault();
    $shipmentTracks->shouldReceive('saveTrack')->andReturnUsing(static function (Track $track): void {
        $track->save();
    })->byDefault();

    if (null !== $createTrack) {
        $shipmentTracks->shouldReceive('createTrack')->andReturnUsing($createTrack)->byDefault();
    }

    return $shipmentTracks;
}
