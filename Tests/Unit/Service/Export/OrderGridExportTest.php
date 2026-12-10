<?php

declare(strict_types=1);

use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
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

it('reads the request options before a PPS export, as the shipment branch does', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->with(Mockery::type(OrderCollection::class))->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->ordered()->andReturnSelf();
    $collection->shouldReceive('setFulfilment')->once()->ordered()->andReturnSelf();

    expect(buildOrderGridExport(Config::EXPORT_MODE_PPS)->export($collection, ['1', '2']))->toBeTrue();
});

it('leaves the shipments to the caller in shipments mode, with the options already read', function () {
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once()->andReturnSelf();
    $collection->shouldReceive('setOptionsFromParameters')->once()->andReturnSelf();
    $collection->shouldNotReceive('setFulfilment');

    expect(buildOrderGridExport(Config::EXPORT_MODE_SHIPMENTS)->export($collection, ['1', '2']))->toBeFalse();
});
