<?php

declare(strict_types=1);

use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Magento\Sales\Helper\Admin;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use MyParcelNL\Magento\Block\Sales\View;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;

/**
 * The MyParcel block of the order view also shows on the shipment page, which registers only the shipment.
 */

function shippingViewWith(array $registered): View
{
    $registry = Mockery::mock(Registry::class);
    $registry->shouldReceive('registry')->andReturnUsing(static fn (string $key) => $registered[$key] ?? null);

    return new View(
        Mockery::mock(Context::class),
        $registry,
        Mockery::mock(Admin::class),
        Mockery::mock(LinkResolver::class),
        Mockery::mock(StoredAccount::class)
    );
}

it('takes the order of the shipment on a shipment page', function () {
    $order    = Mockery::mock(Order::class);
    $shipment = Mockery::mock(Shipment::class);
    $shipment->shouldReceive('getOrder')->andReturn($order);

    expect(shippingViewWith(['current_shipment' => $shipment])->getOrder())->toBe($order);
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
