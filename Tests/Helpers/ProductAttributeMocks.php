<?php

declare(strict_types=1);

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use MyParcelNL\Magento\Service\ProductAttributes;

/**
 * A product collection answering the given rows, recording each id filter it was given.
 *
 * @param array<int,array<string,string|null>> $rows product id => attribute code => value
 * @param null|array                           $loads receives one entry per load, each the ids asked for
 */
function productCollectionFor(array $rows, ?array &$loads = null): ProductCollection
{
    $loads      = [];
    $filtered   = [];
    $collection = Mockery::mock(ProductCollection::class);

    $collection->shouldReceive('addIdFilter')->andReturnUsing(
        static function (array $ids) use (&$filtered, &$loads, $collection) {
            $filtered = $ids;
            $loads[]  = $ids;

            return $collection;
        }
    );
    $collection->shouldReceive('addAttributeToSelect')->andReturnSelf();
    $collection->shouldReceive('getItems')->andReturnUsing(
        static function () use (&$filtered, $rows): array {
            $products = [];

            foreach ($filtered as $productId) {
                if (! array_key_exists($productId, $rows)) {
                    continue;
                }

                $product = Mockery::mock();
                $product->shouldReceive('getId')->andReturn((string) $productId);
                $product->shouldReceive('getData')->andReturnUsing(
                    static fn(string $code) => $rows[$productId][$code] ?? null
                );
                $products[] = $product;
            }

            return $products;
        }
    );

    return $collection;
}

/**
 * A ProductAttributes that answers the given rows through a mocked product collection.
 *
 * @param array<int,array<string,string|null>> $rows product id => attribute code => value
 */
function productAttributesFor(array $rows, ?array &$loads = null): ProductAttributes
{
    $collection = productCollectionFor($rows, $loads);

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('create')->with(ProductCollection::class)->andReturn($collection);

    return new ProductAttributes($objectManager);
}

/**
 * A quote item with a catalogue product id, a qty, a weight and its quote's grand total: what a cart
 * service reads off it.
 *
 * Numbers are stored as the decimal strings Magento loads ('1.0000'), so a missing cast fails a test.
 */
function quoteItemFor(int $productId = 1, float $qty = 1.0, float $weight = 0.0, float $grandTotal = 0.0): DataObject
{
    return new DataObject([
        'product'    => new DataObject(['id' => (string) $productId]),
        'product_id' => (string) $productId,
        'qty'        => sprintf('%.4F', $qty),
        'weight'     => sprintf('%.4F', $weight),
        'quote'      => new DataObject(['grand_total' => sprintf('%.4F', $grandTotal)]),
    ]);
}
