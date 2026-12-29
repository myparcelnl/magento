<?php

declare(strict_types=1);

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Helper\CustomsDeclarationFromOrder;

/**
 * The customs items of an Order v1 order with one row of product 7, as the request sends them.
 *
 * @param array<int,mixed> $references product id => stored external product reference
 */
function orderV1CustomsItems(array $references): array
{
    $product = Mockery::mock(Product::class, [
        'getId'                   => 7,
        'getName'                 => 'Widget',
        'getWeight'               => 250.0,
        'getPrice'                => 10.0,
        'getCountryOfManufacture' => 'CN',
    ]);

    installCustomsObjectManager($product, $references);

    $row = mockOrderRow(7, 'simple', ['getProduct' => $product, 'getQtyShipped' => null, 'getQtyOrdered' => 1]);

    $order = Mockery::mock(Order::class, [
        'getItems'         => [$row],
        'getOrderCurrency' => new DataObject(['code' => 'EUR']),
        'getIncrementId'   => '100000001',
    ]);

    $declaration = (new CustomsDeclarationFromOrder($order))->createCustomsDeclaration();

    return json_decode(json_encode($declaration), true)['items'];
}

it('sends the external product reference of a product that has one', function () {
    expect(orderV1CustomsItems([7 => 'zonos-7'])[0]['external_product_reference'])->toBe('zonos-7');
});
