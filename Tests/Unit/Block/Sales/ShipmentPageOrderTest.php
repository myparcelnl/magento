<?php

declare(strict_types=1);

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;

/**
 * The MyParcel block of the order view also shows on the shipment page, which registers only the shipment.
 */

it('takes the order of the shipment on a shipment page', function () {
    $order    = Mockery::mock(Order::class);
    $shipment = Mockery::mock(Shipment::class);
    $shipment->shouldReceive('getOrder')->andReturn($order);

    expect(salesViewWith(['current_shipment' => $shipment])->getOrder())->toBe($order);
});

it('places the block in the container the shipment page renders', function () {
    $layout = simplexml_load_file(dirname(__DIR__, 4) . '/view/adminhtml/layout/adminhtml_order_shipment_view.xml');

    $blocks = $layout->xpath('//referenceContainer[@name="extra_shipment_info"]/block[@template="order_view.phtml"]');

    expect($blocks)->toHaveCount(1)
        ->and($layout->xpath('//referenceBlock[@name="order_tab_info"]'))->toBe([]);
});

it('leaves the shipping method and charges to the shipment page section', function () {
    $layout = simplexml_load_file(dirname(__DIR__, 4) . '/view/adminhtml/layout/adminhtml_order_shipment_view.xml');
    $hidden = $layout->xpath('//block[@template="order_view.phtml"]/arguments/argument[@name="hide_shipping_method"]');

    expect($hidden)->toHaveCount(1)
        ->and((string) $hidden[0])->toBe('true')
        ->and(file_get_contents(dirname(__DIR__, 4) . '/view/adminhtml/templates/order_view.phtml'))
        ->toContain('<?php if (! $block->getData(\'hide_shipping_method\')): ?>');
});
