<?php

declare(strict_types=1);

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use MyParcelNL\Magento\Model\Sales\TrackTraceHolder;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Sdk\Factory\ConsignmentFactory;
use MyParcelNL\Sdk\Model\MyParcelCustomsItem;

/**
 * The external product reference of each customs item of a label to the US with one row of product 7.
 * The shipment already holds its items, as on the New Shipment page, so both loops add a customs item.
 *
 * @param array<int,mixed> $references product id => stored external product reference
 */
function labelCustomsReferences(array $references): array
{
    $product       = Mockery::mock(Product::class, ['getCountryOfManufacture' => 'CN']);
    $objectManager = installCustomsObjectManager($product, $references);

    $items = [new DataObject([
        'product_id' => 7,
        'name'       => 'Widget',
        'qty'        => 1,
        'weight'     => 250.0,
        'price'      => 10.0,
        'order_item' => mockOrderRow(7),
    ])];

    $shipment = Mockery::mock(Shipment::class, ['getItems' => $items]);
    $shipment->shouldReceive('getData')->with('items')->andReturn($items);

    $holder = newInstanceWithoutConstructor(TrackTraceHolder::class);
    setPrivateProperty($holder, 'objectManager', $objectManager);
    setPrivateProperty($holder, 'weight', $objectManager->get(Weight::class));
    $holder->consignment = ConsignmentFactory::createByCarrierName('postnl')->setCountry('US');

    invokePrivateMethod($holder, 'convertDataForCdCountry', [Mockery::mock(Track::class, ['getShipment' => $shipment])]);

    return array_map(
        static fn(MyParcelCustomsItem $item): ?string => $item->getExternalProductReference(),
        $holder->consignment->getItems()
    );
}

it('puts the external product reference on every customs item of a label', function () {
    expect(labelCustomsReferences([7 => 'zonos-7']))->toBe(['zonos-7', 'zonos-7']);
});
