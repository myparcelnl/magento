<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\OrderGridExport;

function buildOrderGridExport(string $exportMode): OrderGridExport
{
    $orders = Mockery::mock(OrderCollection::class);
    $orders->shouldReceive('addAttributeToFilter')->once()->with('entity_id', ['in' => ['1', '2']]);

    $orderCollectionFactory = Mockery::mock(OrderCollectionFactory::class);
    $orderCollectionFactory->shouldReceive('create')->andReturn($orders);

    $config = createConfig();
    $config->shouldReceive('getExportMode')->andReturn($exportMode);

    return new OrderGridExport($config, $orderCollectionFactory);
}

/** A collection in shipments mode whose selected orders have a shipment, for this request type. */
function createShipmentsModeCollection(string $requestType): MagentoOrderCollection
{
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldNotReceive('setFulfilment');
    $collection->shouldReceive('setNewMagentoShipment')->once()->ordered()->with(false)->andReturnSelf();
    $collection->shouldReceive('reload')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('hasShipment')->once()->ordered()->andReturnTrue();
    $collection->shouldReceive('setMagentoTrack')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('setNewMyParcelTracks')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('createMyParcelConcepts')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('updateMagentoTrack')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('getOption')->with('request_type')->andReturn($requestType);

    return $collection;
}

it('reads the request options, then sends whole orders in PPS mode and makes no shipments or concepts', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->with(Mockery::type(OrderCollection::class))->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('setFulfilment')->once()->ordered()->andReturnSelf();
    $collection->shouldNotReceive('setNewMagentoShipment', 'createMyParcelConcepts');

    expect(buildOrderGridExport(Config::EXPORT_MODE_PPS)->export($collection, ['1', '2']))->toBeFalse();
});

it('makes the shipments and concepts in shipments mode, and asks for the labels', function () {
    $collection = createShipmentsModeCollection('download');

    expect(buildOrderGridExport(Config::EXPORT_MODE_SHIPMENTS)->export($collection, ['1', '2']))->toBeTrue();
});

it('asks for no labels after a concept request', function () {
    $collection = createShipmentsModeCollection(Config::REQUEST_TYPE_CONCEPT);

    expect(buildOrderGridExport(Config::EXPORT_MODE_SHIPMENTS)->export($collection, ['1', '2']))->toBeFalse();
});

it('refuses selected orders without a shipment, and makes no concepts', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection', 'setOptionsFromParameters', 'setNewMagentoShipment', 'reload')->andReturnSelf();
    $collection->shouldReceive('hasShipment')->andReturnFalse();
    $collection->shouldNotReceive('createMyParcelConcepts');

    expect(fn () => buildOrderGridExport(Config::EXPORT_MODE_SHIPMENTS)->export($collection, ['1', '2']))
        ->toThrow(LocalizedException::class, MagentoCollection::ERROR_ORDER_HAS_NO_SHIPMENT);
});
