<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Sales\Model\Order\Item;

/**
 * Reads the optional external product reference of a customs item, for example the Zonos Catalog Item ID.
 *
 * Do not read it through a product collection: with flat catalog on, an export that runs in the
 * frontend area, such as a concept after invoice, does not get this attribute.
 */
class ExternalProductReference
{
    public const ATTRIBUTE_CODE = 'myparcel_external_product_reference';

    /** Magento's configurable product type code, without a dependency on Magento_ConfigurableProduct. */
    private const CONFIGURABLE = 'configurable';

    private ProductResource $productResource;

    public function __construct(ProductResource $productResource)
    {
        $this->productResource = $productResource;
    }

    /**
     * Get the reference of an order row. For a configurable product, the variant comes before the parent.
     */
    public function getForOrderItem(?Item $orderItem): ?string
    {
        if (null === $orderItem) {
            return null;
        }

        foreach ($this->getProductIds($orderItem) as $productId) {
            // Magento answers an empty array without a product or stored value, and false without a product id.
            $reference = $this->productResource->getAttributeRawValue($productId, self::ATTRIBUTE_CODE, 0);

            if (is_string($reference) && '' !== $reference) {
                return $reference;
            }
        }

        return null;
    }

    /**
     * @return int[] most specific product first
     */
    private function getProductIds(Item $orderItem): array
    {
        $rows   = [$orderItem];
        $parent = $orderItem->getParentItem();

        if (self::CONFIGURABLE === $orderItem->getProductType()) {
            $rows = array_merge($orderItem->getChildrenItems(), $rows);
        } elseif ($parent && self::CONFIGURABLE === $parent->getProductType()) {
            $rows[] = $parent;
        }

        return array_map(static fn(Item $row): int => (int) $row->getProductId(), $rows);
    }
}
