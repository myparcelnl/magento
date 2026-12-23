<?php

declare(strict_types=1);

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use MyParcelNL\Magento\Service\Config;

/**
 * The checkout choice in the MyParcel block of the order view and the shipment page.
 */

it('shows a notice for delivery options it cannot parse, so the block keeps rendering', function () {
    mockLoggerFacade()->shouldReceive('warning')->once();

    $order = Mockery::mock(Order::class);
    $order->shouldReceive('getData')->with(Config::FIELD_DELIVERY_OPTIONS)
        ->andReturn('{"carrier":"postnl","deliveryType":"pickup","isPickup":true,"pickupLocation":null}');
    $shipment = Mockery::mock(Shipment::class);
    $shipment->shouldReceive('getOrder')->andReturn($order);

    $view = salesViewWith(['current_shipment' => $shipment]);

    expect((string) $view->getCheckoutOptionsHtml())->toBe('MyParcel options data not found');
});
