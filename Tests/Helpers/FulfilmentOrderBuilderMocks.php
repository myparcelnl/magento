<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Service\Export\FulfilmentOrderBuilder;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * Fixtures for the PPS export path. The object manager and the config come from
 * ShipmentBuilderMocks, which both export builders share; what is added here is the
 * ScopeConfigInterface the order date reads and an order item carrying a product.
 */

/**
 * Drives the real constructor and the real build(). $apiKeyStoreId null means every store resolves
 * to the key, as an inherited default does; pass one to make only that store resolve.
 */
function createFulfilmentOrderBuilder(
    ?string $apiKey = 'test-api-key',
    ?int    $apiKeyStoreId = null,
    array   $configValues = ['print/weight_indication' => 'gram'],
    string  $homeCountry = CountryCodes::CC_NL
): FulfilmentOrderBuilder
{
    $objectManager = mockExportObjectManager(createExportConfig($apiKey, $apiKeyStoreId, $configValues), $homeCountry);

    // No timezone configured, so the created-at string passes through unshifted.
    $scopeConfig = mockScopeConfig();
    $objectManager->shouldReceive('create')->with(ScopeConfigInterface::class)->andReturn($scopeConfig);

    return new FulfilmentOrderBuilder($objectManager);
}

/**
 * An order the PPS builder can convert: a German destination, so age-check and customs never
 * activate, with the same address billing and shipping unless one is overridden.
 */
function createFulfilmentMagentoOrder(array $checkoutDeliveryOptions, array $overrides = []): Order
{
    $address = createAddress([
        'getCountryId' => 'DE',
        'street'       => 'Musterstrasse 1',
        'getFirstname' => 'Jan',
        'getLastname'  => 'Jansen',
    ]);

    return createOrder(array_merge([
        'getShippingAddress' => $address,
        'getBillingAddress'  => $address,
        'getStatus'          => 'processing',
        'getCreatedAt'       => '2026-08-20 10:00:00',
        'getItems'           => [createOrderItem()],
        'deliveryOptions'    => json_encode($checkoutDeliveryOptions),
    ], $overrides));
}

/**
 * A real DataObject rather than a mock: the builder reads the order row through magic getters
 * (getQtyOrdered(), getSku(), getProduct()), which a DataObject gives for free.
 */
function createOrderItem(array $data = [], array $productData = []): DataObject
{
    $product = new DataObject(array_merge([
        'height' => 10,
        'length' => 10,
        'width'  => 10,
    ], $productData));

    // isDummy() is Magento's own rule on a real order item; here the test states the outcome as is_dummy.
    // Only the shipping rule, isDummy(true), answers it, so a call to the price rule fails the test.
    $item = new class extends DataObject {
        public function isDummy($shipment = false): bool
        {
            return $shipment && (bool) $this->getData('is_dummy');
        }
    };

    return $item->setData(array_merge([
        'item_id'     => 1,
        'product_id'  => '1',
        'name'        => 'Test product',
        'description' => 'A product',
        'price'       => 10.0,
        'tax_amount'  => 2.1,
        'qty_ordered' => 1,
        'product'     => $product,
    ], $data));
}
