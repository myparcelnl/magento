<?php

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order\Item;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\ExternalProductReference;
use MyParcelNL\Magento\Service\Weight;

/**
 * The reader on a catalog with these stored values. Magento answers an empty array for an id that is not in it.
 *
 * @param array<int,mixed> $storedValues product id => raw attribute value
 */
function externalProductReferenceReading(array $storedValues): ExternalProductReference
{
    $resource = Mockery::mock(ProductResource::class);
    $resource->shouldReceive('getAttributeRawValue')->andReturnUsing(
        static function (int $productId, string $attribute, int $storeId) use ($storedValues) {
            return 'myparcel_external_product_reference' === $attribute && 0 === $storeId
                ? $storedValues[$productId] ?? []
                : [];
        }
    );

    return new ExternalProductReference($resource);
}

/** An order row; $methods adds or replaces getters. */
function mockOrderRow(int $productId, string $productType = 'simple', array $methods = []): Item
{
    return Mockery::mock(Item::class, $methods + [
        'getProductId'     => (string) $productId,
        'getProductType'   => $productType,
        'getParentItem'    => null,
        'getChildrenItems' => [],
    ]);
}

/**
 * Installs an object manager with the services a customs declaration reads: weights in grams, HS code
 * 610910 for every product, $product as the only product, and these stored references.
 *
 * @param array<int,mixed> $references product id => stored external product reference
 */
function installCustomsObjectManager(Product $product, array $references): ObjectManagerInterface
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->with('print/weight_indication')->andReturn('gram');

    // The HS code still comes from the EAV tables.
    $select = Mockery::mock();
    $select->shouldReceive('from', 'where')->andReturnSelf();
    $connection = Mockery::mock(['select' => $select, 'fetchOne' => '610910']);

    $services = [
        Weight::class                     => new Weight($config),
        ExternalProductReference::class   => externalProductReferenceReading($references),
        ProductRepositoryInterface::class => Mockery::mock(ProductRepositoryInterface::class, ['getById' => $product]),
        ResourceConnection::class         => Mockery::mock(ResourceConnection::class, [
            'getConnection' => $connection,
            'getTableName'  => 'table',
        ]),
    ];

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->andReturnUsing(static fn(string $class) => $services[$class]);
    ObjectManager::setInstance($objectManager);

    return $objectManager;
}
