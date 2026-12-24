<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;

/**
 * Reads the module's own `myparcel_*` product attributes for a batch of products, all in one load.
 *
 * Read through the product collection, never the EAV value tables directly: Adobe Commerce keys
 * those tables on `row_id` and holds one row per scheduled update.
 */
class ProductAttributes
{
    private const PREFIX = 'myparcel_';

    // Column names without the prefix. Setup code keeps its own literals: a setup step installs the
    // name of its own version, and a rename needs a migration of its own.
    public const AGE_CHECK                  = 'age_check';
    public const CLASSIFICATION             = 'classification';
    public const DIGITAL_STAMP              = 'digital_stamp';
    public const DISABLE_CHECKOUT           = 'disable_checkout';
    public const DROPOFF_DELAY              = 'dropoff_delay';
    public const EXCLUDE_PARCEL_LOCKERS     = 'exclude_parcel_lockers';
    public const EXTERNAL_PRODUCT_REFERENCE = 'external_product_reference';
    public const FIT_IN_MAILBOX             = 'fit_in_mailbox';
    public const PRIORITY_DELIVERY          = 'priority_delivery';

    /** Every product attribute UpgradeData installs. Fetched together. */
    private const ATTRIBUTES = [
        self::AGE_CHECK,
        self::CLASSIFICATION,
        self::DIGITAL_STAMP,
        self::DISABLE_CHECKOUT,
        self::DROPOFF_DELAY,
        self::EXCLUDE_PARCEL_LOCKERS,
        self::EXTERNAL_PRODUCT_REFERENCE,
        self::FIT_IN_MAILBOX,
        self::PRIORITY_DELIVERY,
    ];

    private ObjectManagerInterface $objectManager;

    /** @var array<int,array<string,string>> product id => column => value; a loaded product without values is [] */
    private array $loaded = [];

    public function __construct(ObjectManagerInterface $objectManager)
    {
        $this->objectManager = $objectManager;
    }

    /**
     * Get one column for a batch of products. A product without a value is not in the map: do not
     * fill it with an empty string, because each caller reads a missing key as "no opinion".
     *
     * @param  int[] $productIds
     * @return array<int,string> product id => value
     */
    public function getColumn(array $productIds, string $column): array
    {
        $this->preload($productIds);

        $values = [];

        foreach ($productIds as $productId) {
            $value = $this->loaded[(int) $productId][$column] ?? null;

            if (null !== $value) {
                $values[(int) $productId] = $value;
            }
        }

        return $values;
    }

    /**
     * Get one column for the products of a list of quote or order items.
     *
     * @param  DataObject[] $items quote or order items
     * @return array<int,string> product id => value
     */
    public function getColumnForItems(array $items, string $column): array
    {
        return $this->getColumn(array_map(static fn(DataObject $item): int => (int) $item->getProductId(), $items), $column);
    }

    /**
     * Load every attribute of the products not loaded yet, in one query.
     *
     * @param int[] $productIds
     */
    private function preload(array $productIds): void
    {
        $missing = [];

        foreach ($productIds as $productId) {
            $productId = (int) $productId;

            if (! isset($this->loaded[$productId])) {
                $missing[$productId] = $productId;
            }
        }

        if (! $missing) {
            return;
        }

        // Seeded before the query, so a product the collection does not return (deleted, or out of
        // this store) counts as loaded and is never asked for again.
        foreach ($missing as $productId) {
            $this->loaded[$productId] = [];
        }

        /** @var ProductCollection $collection */
        $collection = $this->objectManager->create(ProductCollection::class);
        $collection->addIdFilter(array_values($missing))
                   ->addAttributeToSelect(array_map(
                       static function (string $column): string {
                           return self::PREFIX . $column;
                       },
                       self::ATTRIBUTES
                   ));

        foreach ($collection->getItems() as $product) {
            $values = [];

            foreach (self::ATTRIBUTES as $column) {
                $value = $product->getData(self::PREFIX . $column);

                // An empty string is a row that says nothing, which is the same as no row at all.
                if (null !== $value && '' !== $value) {
                    $values[$column] = (string) $value;
                }
            }

            $this->loaded[(int) $product->getId()] = $values;
        }
    }
}
