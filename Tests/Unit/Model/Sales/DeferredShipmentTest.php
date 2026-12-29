<?php

declare(strict_types=1);

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Convert\Order as ConvertOrder;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;
use Magento\Shipping\Model\ShipmentNotifier;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Sdk\Helper\MyParcelCollection;
use MyParcelNL\Sdk\Model\Consignment\PostNLConsignment;

class DeferredConceptCollection extends MyParcelCollection
{
    public static array $rejectedReferences = [];
    public static bool $failLatestData = false;

    public function createConcepts(): MyParcelCollection
    {
        foreach ($this as $consignment) {
            if (in_array($consignment->getReferenceIdentifier(), self::$rejectedReferences, true)) {
                throw new RuntimeException('API validation rejected');
            }
            $consignment->setConsignmentId(100 + count($this));
        }
        return $this;
    }

    public function setLatestData(int $size = 300): MyParcelCollection
    {
        if (self::$failLatestData) {
            throw new RuntimeException('Status lookup unavailable');
        }
        return $this;
    }
}

class DeferredShipmentResourceCollection extends ShipmentResource\Collection implements IteratorAggregate
{
    private array $fixtureShipments;

    public function __construct(array $shipments)
    {
        $this->fixtureShipments = $shipments;
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->fixtureShipments);
    }
}

class DeferredOrderItemCollection extends OrderResource\Item\Collection implements IteratorAggregate
{
    private array $fixtureItems;

    public function __construct(array $items)
    {
        $this->fixtureItems = $items;
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->fixtureItems);
    }

    public function getItems()
    {
        return $this->fixtureItems;
    }

    public function getItemById($id)
    {
        return $this->fixtureItems[$id] ?? null;
    }
}

class DeferredOrderExportController extends MyParcelNL\Magento\Controller\Adminhtml\Order\CreateAndPrintMyParcelTrack
{
    protected $_objectManager;
}

function deferredShipmentFixture(): array
{
    $collection = Mockery::mock(MagentoOrderCollection::class)->makePartial();
    $manager = Mockery::mock(ObjectManagerInterface::class);
    $messages = Mockery::mock(ManagerInterface::class);
    $messages->shouldReceive('addErrorMessage')->zeroOrMoreTimes();
    $order = Mockery::mock(Order::class)->shouldIgnoreMissing();
    $order->shouldReceive('canShip')->andReturnTrue();
    $order->shouldReceive('getEntityId', 'getId')->andReturn(42);
    $orderItem = Mockery::mock(Order\Item::class)->shouldIgnoreMissing();
    $orderItem->shouldReceive('getQtyToShip')->andReturn(1)->byDefault();
    $orderItem->shouldReceive('getId')->andReturn(7);
    $orderItem->shouldReceive('getIsVirtual', 'isDummy')->andReturnFalse();
    $order->shouldReceive('getAllItems')->andReturn([$orderItem]);
    $shipmentItem = Mockery::mock(Shipment\Item::class)->shouldIgnoreMissing();
    $shipmentItem->shouldReceive('setQty')->with(1)->andReturnSelf();
    $shipmentItem->shouldReceive('getOrderItem')->andReturn($orderItem);
    $shipmentItem->shouldReceive('getQty')->andReturn(1);
    $shipment = Mockery::mock(Shipment::class)->shouldIgnoreMissing();
    $shipment->shouldReceive('getOrder')->andReturn($order)->byDefault();
    $shipment->shouldReceive('getOrderId')->andReturn(42);
    $shipment->shouldReceive('getAllItems')->andReturn([$shipmentItem]);
    $shipment->shouldReceive('addItem')->with($shipmentItem)->andReturnSelf();
    $converter = Mockery::mock(ConvertOrder::class);
    $converter->shouldReceive('toShipment')->with($order)->andReturn($shipment);
    $converter->shouldReceive('itemToShipmentItem')->with($orderItem)->andReturn($shipmentItem);
    $manager->shouldReceive('create')->with('Magento\Sales\Model\Convert\Order')->andReturn($converter)->byDefault();
    $shipmentResource = Mockery::mock(ShipmentResource::class);
    $connection = Mockery::mock(AdapterInterface::class);
    $shipmentResource->shouldReceive('getConnection')->andReturn($connection)->byDefault();
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class)->shouldIgnoreMissing();
    $manager->shouldReceive('get')->with(Psr\Log\LoggerInterface::class)->andReturn($logger)->byDefault();
    $level = 0;
    $plugin = new Magento\Framework\Model\ExecuteCommitCallbacks($logger);
    $connection->shouldReceive('getTransactionLevel')->andReturnUsing(function () use (&$level) { return $level; })->byDefault();
    $connection->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$level, $connection) { ++$level; return $connection; })->byDefault();
    $connection->shouldReceive('commit')->andReturnUsing(function () use (&$level, $connection, $plugin) {
        --$level;
        $plugin->afterCommit($connection, $connection);
        return $connection;
    })->byDefault();
    $connection->shouldReceive('rollBack')->andReturnUsing(function () use (&$level, $connection, $plugin) {
        --$level;
        $plugin->afterRollBack($connection, $connection);
        return $connection;
    })->byDefault();
    $shipmentResource->shouldReceive('addCommitCallback')->andReturnUsing(function ($callback) use ($connection, $shipmentResource) {
        Magento\Framework\Model\CallbackPool::attach(spl_object_hash($connection), $callback);
        return $shipmentResource;
    })->byDefault();
    $shipment->shouldReceive('getAllTracks')->andReturn([])->byDefault();
    $orderResource = Mockery::mock(OrderResource::class);
    $manager->shouldReceive('get')->with(ShipmentResource::class)->andReturn($shipmentResource);
    $manager->shouldReceive('get')->with(OrderResource::class)->andReturn($orderResource);
    $orderResource->shouldReceive('save')->zeroOrMoreTimes()->byDefault();
    $orderResource->shouldReceive('getConnection')->andReturn($connection)->byDefault();
    $orderResource->shouldReceive('getMainTable')->andReturn('sales_order');
    $orderResource->shouldReceive('load')->andReturnSelf()->byDefault();
    $manager->shouldReceive('create')->with(Order::class)->andReturn($order)->byDefault();
    $select = Mockery::mock(Magento\Framework\DB\Select::class);
    $select->shouldReceive('from', 'where', 'forUpdate')->andReturnSelf()->byDefault();
    $connection->shouldReceive('select')->andReturn($select)->byDefault();
    $connection->shouldReceive('fetchRow')->andReturn(['entity_id' => 42, 'state' => 'processing', 'status' => 'processing'])->byDefault();
    $items = Mockery::mock(DeferredOrderItemCollection::class, [[7 => $orderItem]])->makePartial();
    $items->shouldReceive('setOrderFilter', 'setOrder', 'load')->andReturnSelf()->byDefault();
    $items->shouldReceive('getSelect')->andReturn($select);
    $manager->shouldReceive('create')->with(OrderResource\Item\Collection::class)->andReturn($items)->byDefault();
    foreach (['objectManager' => $manager, 'messageManager' => $messages] as $property => $value) {
        $reflection = new ReflectionProperty($collection, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($collection, $value);
    }
    $collection->setOrderCollection([$order]);
    $sdk = new DeferredConceptCollection();
    DeferredConceptCollection::$rejectedReferences = [];
    DeferredConceptCollection::$failLatestData = false;
    $consignment = (new PostNLConsignment())->setReferenceIdentifier('order-42');
    $sdk->push($consignment);
    $collection->myParcelCollection = $sdk;

    return [$collection, $sdk, $shipment, $shipmentResource, $manager, $order, $connection];
}

it('does not register or save a new shipment before a rejected concept', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $registered = false;
    $saved = false;
    $shipment->shouldReceive('register')->andReturnUsing(function () use (&$registered) {
        $registered = true;
    });
    $resource->shouldReceive('save')->andReturnUsing(function () use (&$saved) {
        $saved = true;
    });
    DeferredConceptCollection::$rejectedReferences = ['order-42'];
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($registered)->toBeFalse();
    expect($saved)->toBeFalse();
    expect($collection->myParcelCollection)->toHaveCount(0);
});

it('registers and saves only after the concept is accepted', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $shipment->shouldReceive('register')->once()->andReturnUsing(function () use ($sdk) {
        expect($sdk->first()->getConsignmentId())->toBeGreaterThan(0);
    });
    $resource->shouldReceive('save')->once()->with($shipment)->andReturnUsing(function () use ($shipment) {
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection->first()->getReferenceIdentifier())->toBe('84');
});

it('keeps independently accepted batch entries when another shipment is rejected', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    DeferredConceptCollection::$rejectedReferences = ['order-99'];
    $sdk->prepend((new PostNLConsignment())->setReferenceIdentifier('order-99'));
    $secondOrder = Mockery::mock(Order::class)->shouldIgnoreMissing();
    $secondOrder->shouldReceive('canShip')->andReturnTrue();
    $secondOrder->shouldReceive('getAllItems')->andReturn([]);
    $secondShipment = Mockery::mock(Shipment::class)->shouldIgnoreMissing();
    $secondShipment->shouldReceive('getOrderId')->andReturn(99);
    $secondShipment->shouldNotReceive('register');
    $secondConverter = Mockery::mock(ConvertOrder::class);
    $secondConverter->shouldReceive('toShipment')->with($secondOrder)->andReturn($secondShipment);
    $manager = (new ReflectionProperty($collection, 'objectManager'))->getValue($collection);
    $manager->shouldReceive('create')->with('Magento\\Sales\\Model\\Convert\\Order')->andReturn($secondConverter);
    $firstOrder = $collection->getOrders()[0];
    $secondConverter->shouldReceive('toShipment')->with($firstOrder)->andReturn($shipment);
    $secondConverter->shouldReceive('itemToShipmentItem')->andReturnUsing(function ($item) use ($shipment) {
        return $shipment->getAllItems()[0];
    });
    $collection->setOrderCollection([$firstOrder, $secondOrder]);

    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->andReturnUsing(function () use ($shipment) {
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection)->toHaveCount(1);
    expect($collection->myParcelCollection->first()->getReferenceIdentifier())->toBe('84');
});

it('does not finalize a shipment when not all requested labels are accepted', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $options = new ReflectionProperty($collection, 'options');
    $options->setAccessible(true);
    $options->setValue($collection, ['label_amount' => 2]);
    $shipment->shouldNotReceive('register');
    $resource->shouldNotReceive('save');
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->hasShipment())->toBeFalse();
});

it('preserves accepted concepts if the subsequent status lookup fails', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    DeferredConceptCollection::$failLatestData = true;
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->andReturnUsing(function () use ($shipment) {
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection)->toHaveCount(1);
});

it('leaves pre-existing shipments intact when their export is rejected', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order] = deferredShipmentFixture();
    $order->shouldReceive('canShip')->andReturnFalse();
    $shipment->shouldReceive('getEntityId')->andReturn(84);
    $shipment->shouldNotReceive('register', 'delete');
    $resource->shouldNotReceive('save', 'delete');
    $sdk->first()->setReferenceIdentifier('84');
    DeferredConceptCollection::$rejectedReferences = ['84'];
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($shipment->getEntityId())->toBe(84);
});

it('sends the shipment notification only after acceptance and the local commit', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $notifier = Mockery::mock(ShipmentNotifier::class);
    $manager->shouldReceive('create')->with(ShipmentNotifier::class)->andReturn($notifier);
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->andReturnUsing(function () use ($shipment) {
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $notifier->shouldReceive('notify')->once()->with($shipment)->andReturnUsing(function () use ($connection) {
        expect($connection->getTransactionLevel())->toBe(0);
    });
    $collection->setNewMagentoShipment(true, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection)->toHaveCount(1);
});

it('rolls back local persistence without notifying when shipment save fails', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->andThrow(new RuntimeException('save failed'));
    $connection->shouldNotReceive('commit');
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('critical')->once();
    $logger->shouldReceive('error')->once();
    $manager->shouldReceive('get')->with(Psr\Log\LoggerInterface::class)->andReturn($logger);
    $manager->shouldNotReceive('create')->with(ShipmentNotifier::class);
    $collection->setNewMagentoShipment(true, true)->createMyParcelConcepts();
    $connection->shouldHaveReceived('rollBack')->once();
    expect($collection->myParcelCollection)->toHaveCount(0);
    expect($collection->getUnfinalizedConsignments()['order-42']['consignment_ids'])->toBe([101]);
});

it('propagates concept rejection from the shipment save observer', function () {
    [$collection, $sdk, $shipment] = deferredShipmentFixture();
    DeferredConceptCollection::$rejectedReferences = ['order-42'];
    $collection->shouldReceive('setOptionsFromParameters')->andReturnSelf();
    $collection->shouldReceive('getOptions')->andReturn(['label_amount' => 0]);
    $request = Mockery::mock(Magento\Framework\App\RequestInterface::class);
    $request->shouldReceive('getParam')->with('mypa_create_from_observer')->andReturnTrue();
    $request->shouldReceive('setParams')->with(['myparcel_track_email' => true]);
    $config = Mockery::mock(MyParcelNL\Magento\Service\Config::class);
    $config->shouldReceive('getExportMode')->andReturn(MyParcelNL\Magento\Service\Config::EXPORT_MODE_SHIPMENTS);
    $messages = Mockery::mock(ManagerInterface::class)->shouldIgnoreMissing();
    $observer = (new ReflectionClass(MyParcelNL\Magento\Observer\NewShipment::class))->newInstanceWithoutConstructor();
    foreach (['request' => $request, 'config' => $config, 'orderCollection' => $collection, 'messageManager' => $messages] as $property => $value) {
        $reflection = new ReflectionProperty($observer, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($observer, $value);
    }
    $event = new Magento\Framework\Event(['shipment' => $shipment]);
    $payload = new Magento\Framework\Event\Observer(['event' => $event]);
    expect(fn () => $observer->execute($payload))->toThrow(Magento\Framework\Exception\LocalizedException::class, 'API validation rejected');
});

it('keeps new tracks in memory until the shipment is accepted', function () {
    [$collection, $sdk, $shipment, $resource, $manager] = deferredShipmentFixture();
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('setOrderId', 'setShipment', 'setCarrierCode', 'setTitle', 'setQty', 'setTrackNumber')->andReturnSelf();
    $track->shouldNotReceive('save');
    $manager->shouldReceive('create')->with(Track::class)->andReturn($track);
    $shipment->shouldReceive('addTrack')->once()->with($track);
    $method = new ReflectionMethod($collection, 'setNewMagentoTrack');
    $method->setAccessible(true);
    expect($method->invoke($collection, $shipment))->toBe($track);
});

it('includes prepared shipments when selecting shipments for export', function () {
    [$collection, $sdk, $shipment, $resource, $manager] = deferredShipmentFixture();
    $shipments = Mockery::mock(ShipmentResource\Collection::class);
    $shipments->shouldReceive('addAttributeToFilter')->with('order_id', ['in' => [42]])->once();
    $shipments->shouldReceive('load')->once();
    $shipments->shouldReceive('addItem')->with($shipment)->once();
    $manager->shouldReceive('create')->with(ShipmentResource\Collection::class)->andReturn($shipments);
    $collection->setNewMagentoShipment(false, true);
    $method = new ReflectionMethod(MagentoOrderCollection::class, 'getShipmentsCollection');
    $method->setAccessible(true);
    expect($method->invoke($collection))->toBe($shipments);
    expect($collection->hasShipment())->toBeTrue();
});

it('attaches accepted concept ids to prepared tracks before saving the shipment', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('setData')->with('myparcel_consignment_id', 101)->once()->globally()->ordered();
    $track->shouldReceive('setData')->with('myparcel_status', 1)->once();
    $shipment->shouldReceive('getAllTracks')->andReturn([$track]);
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->globally()->ordered()->andReturnUsing(function () use ($shipment) {
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection->first()->getConsignmentId())->toBe(101);
});

it('sends tracking emails only for accepted shipments in a mixed export', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order] = deferredShipmentFixture();
    $order->shouldReceive('canShip')->andReturnFalse();
    $collection->setNewMagentoShipment(false, true);
    $sdk->first()->setReferenceIdentifier('order-42')->setConsignmentId(101);
    $acceptedTrack = Mockery::mock(Track::class);
    $acceptedTrack->shouldReceive('getData')->with('myparcel_consignment_id')->andReturn(101);
    $shipment->shouldReceive('getAllTracks')->andReturn([$acceptedTrack]);
    $shipment->shouldReceive('getEntityId')->andReturn(84);
    $rejectedShipment = Mockery::mock(Shipment::class)->shouldIgnoreMissing();
    $rejectedShipment->shouldReceive('getEntityId')->andReturn(99);
    $rejectedShipment->shouldReceive('getAllTracks')->andReturn([]);
    $shipments = new DeferredShipmentResourceCollection([$shipment, $rejectedShipment]);
    $collection->shouldAllowMockingProtectedMethods()->shouldReceive('getShipmentsCollection')->andReturn($shipments);
    $sender = Mockery::mock(MyParcelNL\Magento\Model\Order\Email\Sender\TrackSender::class);
    $sender->shouldReceive('isEnabled')->andReturnTrue();
    $sender->shouldReceive('send')->with($shipment)->once();
    $sender->shouldNotReceive('send')->with($rejectedShipment);
    (new ReflectionProperty($collection, 'trackSender'))->setValue($collection, $sender);
    expect($collection->sendTrackEmails())->toBe($collection);
});

it('keeps immediate shipment creation available for confirmed fulfilment updates', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once()->with($shipment);
    expect($collection->setNewMagentoShipment(false))->toBe($collection);
});

it('restores order state and item data when the order save fails', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $data = ['entity_id' => 42, 'state' => 'processing', 'status' => 'processing', 'is_in_process' => false];
    $original = $data;
    $order->shouldReceive('getData')->andReturnUsing(function () use (&$data) { return $data; });
    $order->shouldReceive('setData')->andReturnUsing(function ($restored) use (&$data, $order) {
        $data = $restored;
        return $order;
    });
    $order->shouldReceive('getState')->andReturnUsing(function () use (&$data) { return $data['state']; });
    $item = $shipment->getAllItems()[0]->getOrderItem();
    $itemData = ['item_id' => 7, 'qty_shipped' => 0];
    $item->shouldReceive('getData')->andReturnUsing(function () use (&$itemData) { return $itemData; });
    $item->shouldReceive('setData')->andReturnUsing(function ($restored) use (&$itemData, $item) {
        $itemData = $restored;
        return $item;
    });
    $item->shouldReceive('getQtyShipped')->andReturnUsing(function () use (&$itemData) { return $itemData['qty_shipped']; });
    $shipment->shouldReceive('register')->once()->andReturnUsing(function () use (&$itemData) { $itemData['qty_shipped'] = 1; });
    $resource->shouldReceive('save')->once();
    $orderResource = $manager->get(OrderResource::class);
    $attempt = 0;
    $savedData = null;
    $orderResource->shouldReceive('save')->andReturnUsing(function () use (&$data, &$attempt, &$savedData) {
        if (++$attempt === 1) {
            $data['state'] = 'complete';
            $data['status'] = 'complete';
            throw new RuntimeException('order persistence failed after state handler');
        }
        $savedData = $data;
    });
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class)->shouldIgnoreMissing();
    $manager->shouldReceive('get')->with(Psr\Log\LoggerInterface::class)->andReturn($logger);
    expect($collection->setNewMagentoShipment(false))->toBe($collection);
    $connection->shouldHaveReceived('rollBack')->once();
    expect($savedData)->toBe($original);
    expect($data)->toBe($original);
    expect($itemData['qty_shipped'])->toBe(0);
});

it('excludes incomplete responses from printable concepts and retains reconciliation ids', function () {
    [$collection, $sdk, $shipment, $resource, $manager] = deferredShipmentFixture();
    (new ReflectionProperty($collection, 'options'))->setValue($collection, ['label_amount' => 2]);
    $manager->get(Psr\Log\LoggerInterface::class)->shouldReceive('error')->once()->with(
        'MyParcel concepts could not be linked to a Magento shipment.',
        ['order_id' => 42, 'consignment_ids' => [101]]
    );
    $shipment->shouldNotReceive('register');
    $resource->shouldNotReceive('save');
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($collection->myParcelCollection)->toHaveCount(0);
    expect($collection->getUnfinalizedConsignments()['order-42']['consignment_ids'])->toBe([101]);
});

it('waits for the outermost commit before notifying and discards notifications on rollback', function (bool $rollBack) {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $level = 1;
    $notifiedAt = [];
    $plugin = new Magento\Framework\Model\ExecuteCommitCallbacks(Mockery::mock(Psr\Log\LoggerInterface::class)->shouldIgnoreMissing());
    $connection->shouldReceive('getTransactionLevel')->andReturnUsing(function () use (&$level) { return $level; });
    $connection->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$level, $connection) { ++$level; return $connection; });
    $connection->shouldReceive('commit')->andReturnUsing(function () use (&$level, $connection, $plugin) {
        --$level;
        $plugin->afterCommit($connection, $connection);
        return $connection;
    });
    $connection->shouldReceive('rollBack')->andReturnUsing(function () use (&$level, $connection, $plugin) {
        --$level;
        $plugin->afterRollBack($connection, $connection);
        return $connection;
    });
    $resource->shouldReceive('addCommitCallback')->andReturnUsing(function ($callback) use ($connection, $resource) {
        Magento\Framework\Model\CallbackPool::attach(spl_object_hash($connection), $callback);
        return $resource;
    });
    $notifier = Mockery::mock(ShipmentNotifier::class);
    $notifier->shouldReceive('notify')->andReturnUsing(function () use (&$notifiedAt, &$level) { $notifiedAt[] = $level; });
    $manager->shouldReceive('create')->with(ShipmentNotifier::class)->andReturn($notifier);
    $shipment->shouldReceive('register')->once();
    $resource->shouldReceive('save')->once();
    $collection->createMagentoShipment($order, true);
    expect($notifiedAt)->toBe([]);
    if ($rollBack) {
        $connection->rollBack();
        expect($notifiedAt)->toBe([]);
    } else {
        $connection->commit();
        expect($notifiedAt)->toBe([0]);
    }
})->with([false, true]);

it('does not continue the controller label path for unfinalized concepts', function (bool $incomplete) {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    if ($incomplete) {
        (new ReflectionProperty($collection, 'options'))->setValue($collection, ['label_amount' => 2]);
        $resource->shouldNotReceive('save');
    } else {
        $resource->shouldReceive('save')->andThrow(new RuntimeException('shipment persistence failed'));
    }
    $manager->shouldReceive('get')->with(Psr\Log\LoggerInterface::class)->andReturn(Mockery::mock(Psr\Log\LoggerInterface::class)->shouldIgnoreMissing());
    $controller = Mockery::mock(DeferredOrderExportController::class)->makePartial();
    $request = Mockery::mock(Magento\Framework\App\RequestInterface::class);
    $request->shouldReceive('getParam')->with('selected_ids')->andReturn('42');
    $request->shouldReceive('setParams')->with(['myparcel_track_email' => true]);
    $controller->shouldReceive('getRequest')->andReturn($request);
    $order->shouldReceive('load')->with('42')->andReturnSelf();
    $order->shouldReceive('getShippingAddress')->andReturn(new Magento\Framework\DataObject([
        'street' => ['Antareslaan 31'], 'postcode' => '2132JE', 'country_id' => 'NL',
    ]));
    $manager->shouldReceive('get')->with(Order::class)->andReturn($order);
    $orders = Mockery::mock(OrderResource\Collection::class);
    $orders->shouldReceive('addAttributeToFilter')->once();
    $manager->shouldReceive('get')->with(MagentoOrderCollection::PATH_MODEL_ORDER_COLLECTION)->andReturn($orders);
    $collection->shouldReceive('setOrderCollection')->with($orders)->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters', 'syncMagentoToMyparcel', 'setMagentoTrack', 'setNewMyParcelTracks', 'updateMagentoTrack', 'addReturnShipments', 'sendTrackEmails', 'downloadPdfOfLabels')->andReturnSelf();
    $collection->shouldReceive('getOption')->with('request_type')->andReturn('download');
    $printed = false;
    $collection->shouldReceive('setPdfOfLabels')->andReturnUsing(function () use (&$printed, $collection) { $printed = true; return $collection; });
    $config = Mockery::mock(MyParcelNL\Magento\Service\Config::class);
    $config->shouldReceive('getExportMode')->andReturn(MyParcelNL\Magento\Service\Config::EXPORT_MODE_SHIPMENTS);
    foreach (['orderCollection' => $collection, 'config' => $config, '_objectManager' => $manager] as $property => $value) {
        (new ReflectionProperty($property === '_objectManager' ? $controller : MyParcelNL\Magento\Controller\Adminhtml\Order\CreateAndPrintMyParcelTrack::class, $property))->setValue($controller, $value);
    }
    (new ReflectionMethod(MyParcelNL\Magento\Controller\Adminhtml\Order\CreateAndPrintMyParcelTrack::class, 'massAction'))->invoke($controller);
    expect($printed)->toBeFalse();
    if (! $incomplete) {
        $connection->shouldHaveReceived('rollBack')->once();
    }
})->with([false, true]);

it('rejects prepared quantities already shipped by another export', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $locked = false;
    $connection->shouldReceive('fetchRow')->andReturnUsing(function () use (&$locked) {
        $locked = true;
        return ['entity_id' => 42, 'state' => 'processing', 'status' => 'processing'];
    });
    $currentItem = Mockery::mock(Order\Item::class)->shouldIgnoreMissing();
    $currentItem->shouldReceive('getId')->andReturn(7);
    $currentItem->shouldReceive('getQtyToShip')->andReturn(0);
    $items = Mockery::mock(DeferredOrderItemCollection::class, [[7 => $currentItem]])->makePartial();
    $select = Mockery::mock(Magento\Framework\DB\Select::class);
    $select->shouldReceive('forUpdate')->with(true)->once()->andReturnSelf();
    $items->shouldReceive('getSelect')->andReturn($select);
    $items->shouldReceive('setOrderFilter', 'setOrder', 'load')->andReturnSelf();
    $manager->shouldReceive('create')->with(OrderResource\Item\Collection::class)->andReturn($items);
    $registered = false;
    $shipment->shouldReceive('register')->andReturnUsing(function () use (&$registered) { $registered = true; });
    $resource->shouldNotReceive('save');
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($registered)->toBeFalse();
    expect($locked)->toBeTrue();
    expect($collection->myParcelCollection)->toHaveCount(0);
    expect($collection->getUnfinalizedConsignments()['order-42']['consignment_ids'])->toBe([101]);
});

it('locks and reloads the order and items before registering the prepared shipment', function () {
    [$collection, $sdk, $shipment, $resource, $manager, $order, $connection] = deferredShipmentFixture();
    $events = [];
    $registeredAfter = null;
    $boundItem = null;
    $itemsLocked = false;
    $connection->shouldReceive('fetchRow')->andReturnUsing(function () use (&$events) {
        $events[] = 'order locked';
        return ['entity_id' => 42, 'state' => 'processing', 'status' => 'processing'];
    });
    $freshOrder = Mockery::mock(Order::class)->shouldIgnoreMissing();
    $freshOrder->shouldReceive('canShip')->andReturnTrue();
    $freshItem = Mockery::mock(Order\Item::class)->shouldIgnoreMissing();
    $freshItem->shouldReceive('getId')->andReturn(7);
    $freshItem->shouldReceive('getQtyToShip')->andReturn(1);
    $freshOrder->shouldReceive('getAllItems')->andReturn([$freshItem]);
    $manager->shouldReceive('create')->with(Order::class)->andReturn($freshOrder);
    $orderResource = $manager->get(OrderResource::class);
    $orderResource->shouldReceive('load')->with($freshOrder, 42)->andReturnUsing(function () use (&$events) { $events[] = 'order reloaded'; });
    $items = Mockery::mock(DeferredOrderItemCollection::class, [[7 => $freshItem]])->makePartial();
    $items->shouldReceive('setOrderFilter')->with($freshOrder)->andReturnSelf();
    $items->shouldReceive('setOrder')->with('item_id', 'ASC')->andReturnSelf();
    $select = Mockery::mock(Magento\Framework\DB\Select::class);
    $select->shouldReceive('forUpdate')->with(true)->andReturnUsing(function () use (&$itemsLocked, $select) { $itemsLocked = true; return $select; });
    $items->shouldReceive('getSelect')->andReturn($select);
    $items->shouldReceive('load')->andReturnUsing(function () use (&$events) { $events[] = 'items reloaded with lock'; });
    $manager->shouldReceive('create')->with(OrderResource\Item\Collection::class)->andReturn($items);
    $shipment->shouldReceive('setOrder')->with($freshOrder)->andReturnUsing(function () use ($shipment, $freshOrder) {
        $shipment->shouldReceive('getOrder')->andReturn($freshOrder);
    });
    $shipment->getAllItems()[0]->shouldReceive('setOrderItem')->with($freshItem)->andReturnUsing(function ($item) use (&$boundItem) { $boundItem = $item; });
    $shipment->shouldReceive('register')->once()->andReturnUsing(function () use (&$events, &$registeredAfter) {
        $registeredAfter = $events;
    });
    $resource->shouldReceive('save')->once()->andReturnUsing(function () use ($shipment) { $shipment->shouldReceive('getEntityId')->andReturn(84); });
    $orderResource->shouldReceive('save')->with($freshOrder);
    $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
    expect($registeredAfter)->toBe(['order locked', 'order reloaded', 'items reloaded with lock']);
    expect($itemsLocked)->toBeTrue();
    expect($boundItem)->toBe($freshItem);
    expect($collection->myParcelCollection)->toHaveCount(1);
});

it('does not save stale orders while preparing deferred tracks', function () {
    [$collection, $sdk, $shipment, $resource, $manager] = deferredShipmentFixture();
    $collection->setNewMagentoShipment(false, true);
    $collection->shouldAllowMockingProtectedMethods()->shouldReceive('getShipmentsCollection')
        ->andReturn(new DeferredShipmentResourceCollection([]));
    $saved = false;
    $manager->get(OrderResource::class)->shouldReceive('save')->andReturnUsing(function () use (&$saved) { $saved = true; });
    $collection->setMagentoTrack();
    expect($saved)->toBeFalse();
});

it('unwinds resource transaction levels and propagates an unsafe enclosing failure', function (bool $error) {
    if (! is_subclass_of(ShipmentResource::class, Magento\Framework\Model\ResourceModel\Db\AbstractDb::class)) {
        $this->markTestSkipped('Requires the Magento Sales resource lifecycle.');
    }
    [$collection, $sdk, $shipment, $resource, $manager, $order] = deferredShipmentFixture();
    $connection = (new ReflectionClass(Magento\Framework\DB\Adapter\Pdo\Mysql::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($connection, '_transactionLevel'))->setValue($connection, 1);
    $resource->makePartial()->shouldAllowMockingProtectedMethods();
    $resource->shouldReceive('getConnection')->andReturn($connection);
    $resource->shouldReceive('isModified')->andReturnTrue();
    $manager->get(OrderResource::class)->shouldReceive('getConnection')->andReturn($connection);
    $failure = $error ? new TypeError('shipment validation error') : new RuntimeException('shipment validation rejected');
    $shipment->shouldReceive('validateBeforeSave')->andThrow($failure);
    $caught = null;
    try {
        $collection->createMagentoShipment($order, false);
    } catch (Throwable $exception) {
        $caught = $exception;
    }
    try {
        expect($connection->getTransactionLevel())->toBe(1);
        expect($caught)->toBe($failure);
        expect((new ReflectionProperty($connection, '_isRolledBack'))->getValue($connection))->toBeTrue();
    } finally {
        (new ReflectionProperty($connection, '_transactionLevel'))->setValue($connection, 0);
    }
})->with([true, false]);

it('finalizes a multi-collo main concept when the secondary lookup fails', function () {
    [$collection, $sdk, $shipment, $resource] = deferredShipmentFixture();
    $sdk = new MyParcelCollection();
    $consignment = (new PostNLConsignment())
        ->setApiKey('test-api-key')
        ->setReferenceIdentifier('order-42')
        ->setCountry('NL')
        ->setPerson('Test Recipient')
        ->setCity('Hoofddorp')
        ->setFullStreet('Antareslaan 31')
        ->setPostalCode('2132JE')
        ->setPackageType(1)
        ->setTotalWeight(1000);
    $sdk->addMultiCollo($consignment, 2);
    $collection->myParcelCollection = $sdk;
    (new ReflectionProperty($collection, 'options'))->setValue($collection, ['label_amount' => 2]);
    $tracks = [Mockery::mock(Track::class)->shouldIgnoreMissing(), Mockery::mock(Track::class)->shouldIgnoreMissing()];
    foreach ($tracks as $track) {
        $track->shouldReceive('setData')->andReturnSelf();
    }
    $shipment->shouldReceive('getAllTracks')->andReturn($tracks);
    $trackCollection = Mockery::mock(ShipmentResource\Track\Collection::class);
    $trackCollection->shouldReceive('removeAllItems', 'addItem')->andReturnSelf();
    $shipment->shouldReceive('getTracksCollection')->andReturn($trackCollection);
    $persistedTracks = [];
    $shipment->shouldReceive('setTracks')->andReturnUsing(function ($mapped) use (&$persistedTracks) { $persistedTracks = $mapped; });
    $saved = false;
    $resource->shouldReceive('save')->andReturnUsing(function () use (&$saved, $shipment) {
        $saved = true;
        $shipment->shouldReceive('getEntityId')->andReturn(84);
    });
    $requests = [];
    $curl = Mockery::mock(MyParcelNL\Sdk\Helper\MyParcelCurl::class);
    $curl->shouldReceive('write')->andReturnUsing(function ($method, $url, $headers, $body) use (&$requests, $curl) {
        $requests[] = ['method' => $method, 'body' => json_decode($body, true)];
        if ($method === 'GET') {
            throw new RuntimeException('secondary lookup unavailable');
        }
        return $curl;
    });
    $curl->shouldReceive('getResponse')->andReturn(['code' => 200, 'headers' => [], 'response' => json_encode([
        'data' => ['ids' => [['id' => 12345, 'reference_identifier' => 'order-42']]],
    ])]);
    $curl->shouldReceive('close')->andReturnSelf();
    MyParcelNL\Sdk\Model\MyParcelRequest::setCurlFactory(fn () => $curl);
    try {
        $collection->setNewMagentoShipment(false, true)->createMyParcelConcepts();
        expect(array_column($requests, 'method'))->toBe(['POST', 'GET']);
        expect($requests[0]['body']['data']['shipments'])->toHaveCount(1);
        expect($requests[0]['body']['data']['shipments'][0]['secondary_shipments'])->toHaveCount(1);
        expect($saved)->toBeTrue();
        expect($collection->myParcelCollection->first()->getConsignmentId())->toBe(12345);
        expect($persistedTracks)->toHaveCount(1);
        expect($collection->getUnfinalizedConsignments())->toBe([]);
    } finally {
        MyParcelNL\Sdk\Model\MyParcelRequest::setCurlFactory(null);
    }
});

function shipmentObserverFixture(string $mode): array
{
    [$collection, $ignoredSdk, $shipment, $resource, $ignoredManager, $order] = deferredShipmentFixture();
    $consignment = (new PostNLConsignment())->setReferenceIdentifier('order-42');
    $sdk = Mockery::mock(MyParcelCollection::class, [[$consignment]])->makePartial();
    $sdk->shouldReceive('addConsignment')->andReturnSelf();
    $sdk->shouldReceive('createConcepts')->andReturnUsing(function () use ($consignment, $sdk) {
        $consignment->setConsignmentId(101);
        return $sdk;
    })->byDefault();
    $sdk->shouldReceive('setLatestData')->andReturnSelf()->byDefault();
    $collection->myParcelCollection = $sdk;
    $collection->shouldReceive('setOptionsFromParameters')->andReturnSelf();
    $collection->shouldReceive('getOptions')->andReturn(['label_amount' => 1]);
    $collection->shouldReceive('canUseMultiCollo')->andReturnFalse();
    $collection->shouldReceive('getHtmlForGridColumnsByTracks')->andReturn(['track_status' => '', 'track_number' => ''])->byDefault();
    $collection->shouldReceive('setFulfilment')->andReturnSelf()->byDefault();
    $order->shouldReceive('setData', 'save')->andReturnSelf();
    $trackData = [];
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('setData')->andReturnUsing(function ($key, $value) use (&$trackData, $track) {
        $trackData[$key] = $value;
        return $track;
    });
    $track->shouldReceive('getData')->andReturnUsing(function ($key) use (&$trackData) { return $trackData[$key] ?? null; });
    $holder = Mockery::mock(MyParcelNL\Magento\Model\Sales\TrackTraceHolder::class);
    $holder->consignment = $consignment;
    $holder->mageTrack = $track;
    $holder->shouldReceive('createTrackTraceFromShipment', 'convertDataFromMagentoToApi')->andReturnSelf();
    $manager = Mockery::mock(Magento\Framework\App\ObjectManager::class);
    $manager->shouldReceive('create')->with(MyParcelNL\Magento\Model\Sales\TrackTraceHolder::class, ['order' => $order])->andReturn($holder);
    $orders = Mockery::mock(OrderResource\Collection::class);
    $orders->shouldReceive('addAttributeToFilter')->andReturnSelf();
    $manager->shouldReceive('get')->with(MagentoOrderCollection::PATH_MODEL_ORDER_COLLECTION)->andReturn($orders);
    $collection->shouldReceive('setOrderCollection')->with($orders)->andReturnSelf();
    $request = Mockery::mock(Magento\Framework\App\RequestInterface::class);
    $request->shouldReceive('getParam')->with('mypa_create_from_observer')->andReturnTrue();
    $request->shouldReceive('setParams')->with(['myparcel_track_email' => true]);
    $config = Mockery::mock(MyParcelNL\Magento\Service\Config::class);
    $config->shouldReceive('getExportMode')->andReturn($mode);
    $messages = Mockery::mock(ManagerInterface::class);
    $messages->shouldReceive('addErrorMessage')->zeroOrMoreTimes()->byDefault();
    $messages->shouldReceive('hasMessages')->andReturnFalse();
    $observer = (new ReflectionClass(MyParcelNL\Magento\Observer\NewShipment::class))->newInstanceWithoutConstructor();
    foreach (['request' => $request, 'config' => $config, 'orderCollection' => $collection, 'messageManager' => $messages, 'objectManager' => $manager] as $property => $value) {
        (new ReflectionProperty($observer, $property))->setValue($observer, $value);
    }
    $event = new Magento\Framework\Event(['shipment' => $shipment]);
    $payload = new Magento\Framework\Event\Observer(['event' => $event]);
    return [$observer, $payload, $sdk, $shipment, $track, $collection, $messages];
}

it('keeps accepted observer concepts attached when status lookup fails', function () {
    [$observer, $payload, $sdk, $shipment, $track, $collection, $messages] = shipmentObserverFixture(
        MyParcelNL\Magento\Service\Config::EXPORT_MODE_SHIPMENTS
    );
    $sdk->shouldReceive('setLatestData')->andThrow(new RuntimeException('status lookup unavailable'));
    $messages->shouldReceive('addErrorMessage')->with('status lookup unavailable')->once();
    $shipment->shouldReceive('addTrack')->with($track)->once();
    expect($observer->execute($payload))->toBeNull();
    expect($track->getData('myparcel_consignment_id'))->toBe(101);
});

it('tolerates PPS and grid errors in the shipment save observer', function (bool $pps) {
    [$observer, $payload, $sdk, $shipment, $track, $collection, $messages] = shipmentObserverFixture(
        $pps ? MyParcelNL\Magento\Service\Config::EXPORT_MODE_PPS : MyParcelNL\Magento\Service\Config::EXPORT_MODE_SHIPMENTS
    );
    if ($pps) {
        $sdk->shouldNotReceive('createConcepts');
        $collection->shouldReceive('setFulfilment')->andThrow(new RuntimeException('PPS export failed'));
    } else {
        $collection->shouldReceive('getHtmlForGridColumnsByTracks')->andThrow(new RuntimeException('track grid failed'));
    }
    $messages->shouldReceive('addErrorMessage')->with($pps ? 'PPS export failed' : 'track grid failed')->once();
    expect($observer->execute($payload))->toBeNull();
})->with([true, false]);
