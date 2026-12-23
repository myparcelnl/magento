<?php

declare(strict_types=1);

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Model\Quote\SaveOrderBeforeSalesModelQuoteObserver;
use MyParcelNL\Magento\Model\Sales\Repository\DeliveryRepository;
use MyParcelNL\Magento\Service\CheckoutChoiceGuard;
use MyParcelNL\Magento\Service\Config;

/**
 * Run the observer for a MyParcel quote whose delivery options column holds $stored.
 *
 * @return array<string, mixed> what the order was given, by field
 */
function orderDataAfterQuote(?string $stored, ?CheckoutChoiceGuard $guard = null): array
{
    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('hasData')->with(Config::FIELD_DELIVERY_OPTIONS)->andReturnTrue();
    $quote->shouldReceive('getData')->with(Config::FIELD_DELIVERY_OPTIONS)->andReturn($stored);
    $quote->shouldReceive('getShippingAddress')->andReturn(new DataObject(['shipping_method' => 'myparcel_postnl']));
    $quote->shouldReceive('getId')->andReturn(9);

    $written = [];
    $order   = Mockery::mock(Order::class);
    $order->shouldReceive('getShippingAddress')->andReturn(new DataObject(['country_id' => 'BE']));
    $order->shouldReceive('setData')->andReturnUsing(static function ($key, $value) use (&$written, $order) {
        $written[$key] = $value;

        return $order;
    });

    $delivery = Mockery::mock(DeliveryRepository::class);
    $delivery->shouldReceive('getDropOffDayFromDeliveryOptions')->andReturn('2026-11-25');
    $delivery->shouldReceive('getCarrierFromDeliveryOptions')->andReturn('postnl');

    $observer = new Observer(['event' => new DataObject(['quote' => $quote, 'order' => $order])]);

    (new SaveOrderBeforeSalesModelQuoteObserver($delivery, $guard ?? passingCheckoutChoiceGuard()))->execute($observer);

    return $written;
}

it('copies no delivery options from an empty column', function (?string $stored) {
    // The export would throw "Unable to unserialize value" on an order that holds ''.
    expect(orderDataAfterQuote($stored))->toBe([]);
})->with([
    'null'         => [null],
    'empty string' => [''],
]);

it('copies the delivery options, drop-off day and carrier of a choice', function () {
    $written = orderDataAfterQuote('{"carrier":"postnl","deliveryType":"standard"}');
    $stored  = json_decode($written[Config::FIELD_DELIVERY_OPTIONS], true);

    expect($stored)->toMatchArray(['carrier' => 'postnl', 'deliveryType' => 'standard', 'isPickup' => false])
        ->and($written[Config::FIELD_DROP_OFF_DAY])->toBe('2026-11-25')
        ->and($written[Config::FIELD_MYPARCEL_CARRIER])->toBe('postnl');
});

/** The quote holds the widget's output; the order must store an unticked option as inherit. */
it('stores an option the customer did not tick as inherit on the order', function () {
    $raw = json_encode([
        'carrier'         => 'postnl',
        'deliveryType'    => 'standard',
        'shipmentOptions' => ['signature' => false, 'onlyRecipient' => true],
    ]);

    expect(json_decode(orderDataAfterQuote($raw)[Config::FIELD_DELIVERY_OPTIONS], true)['shipmentOptions'])
        ->toMatchArray(['signature' => null, 'only_recipient' => true]);
});

it('copies no field to the order that only the merchant sets', function () {
    $raw = json_encode([
        'carrier'            => 'postnl',
        'deliveryType'       => 'standard',
        'labelAmount'        => 100000,
        'digitalStampWeight' => 2000,
        'physicalProperties' => ['height' => 99999],
        'merchantOptions'    => ['large_format'],
    ]);

    expect(json_decode(orderDataAfterQuote($raw)[Config::FIELD_DELIVERY_OPTIONS], true))
        ->not->toHaveKeys(['labelAmount', 'digitalStampWeight', 'physicalProperties', 'merchantOptions']);
});

it('gives the order no delivery options when the quote holds none it can read', function () {
    mockLoggerFacade()->shouldReceive('warning')->once();

    // Without deliveryType the export would read the stored data through its degrade path, label amount included.
    expect(orderDataAfterQuote('{"carrier":"postnl","labelAmount":100000}'))->toBe([]);
});

it('gives the order only what the checkout offered for the order address', function () {
    $guard = Mockery::mock(CheckoutChoiceGuard::class);
    $guard->shouldReceive('keepOffered')->once()
        ->with(Mockery::type(Quote::class), 'BE', Mockery::on(static fn (array $choice) => 'morning' === $choice['deliveryType']))
        ->andReturnUsing(static fn ($quote, $country, array $choice) => ['deliveryType' => 'standard'] + $choice);

    $written = orderDataAfterQuote('{"carrier":"postnl","deliveryType":"morning","packageType":"package"}', $guard);

    expect(json_decode($written[Config::FIELD_DELIVERY_OPTIONS], true)['deliveryType'])->toBe('standard');
});

it('gives the order no delivery options when the check drops the whole choice', function () {
    $guard = Mockery::mock(CheckoutChoiceGuard::class);
    $guard->shouldReceive('keepOffered')->once()->andReturnNull();

    expect(orderDataAfterQuote('{"carrier":"dpd","deliveryType":"standard","packageType":"package"}', $guard))->toBe([]);
});
