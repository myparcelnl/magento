<?php

declare(strict_types=1);

use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository\SaveHandler;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Checkout\ShippingMethods;
use MyParcelNL\Magento\Service\Config;

it('stores the widget output on the quote without the fields only the merchant sets, and unticked options inheriting', function () {
    $written = [];
    $quote   = Mockery::mock(Quote::class);
    $quote->shouldReceive('addData')->andReturnUsing(static function (array $data) use (&$written, $quote) {
        $written = $data;

        return $quote;
    });

    $session = Mockery::mock(Session::class);
    $session->shouldReceive('getQuote')->andReturn($quote);

    $saver = Mockery::mock(SaveHandler::class);
    $saver->shouldReceive('save')->once()->with($quote);
    mockLoggerFacade([SaveHandler::class => $saver]);

    $carrier = Mockery::mock(Carrier::class);
    $carrier->shouldReceive('getMethodForFrontend')->with($quote)->andReturn([]);

    (new ShippingMethods($session, $carrier))->getFromDeliveryOptions([[
        'carrier'            => 'postnl',
        'deliveryType'       => 'standard',
        'labelAmount'        => 100000,
        'physicalProperties' => ['height' => 99999],
        'shipmentOptions'    => ['signature' => false],
    ]]);

    expect(json_decode($written[Config::FIELD_DELIVERY_OPTIONS], true))
        ->toMatchArray(['carrier' => 'postnl', 'deliveryType' => 'standard'])
        ->not->toHaveKeys(['labelAmount', 'physicalProperties'])
        ->and(json_decode($written[Config::FIELD_DELIVERY_OPTIONS], true)['shipmentOptions']['signature'])->toBeNull();
});

it('answers nothing and logs delivery options it cannot read, instead of an HTTP 500', function () {
    $quote = Mockery::mock(Quote::class);
    $quote->shouldNotReceive('addData');

    $session = Mockery::mock(Session::class);
    $session->shouldReceive('getQuote')->andReturn($quote);

    mockLoggerFacade()->shouldReceive('warning')->once()->with('Checkout sent delivery options that cannot be read', Mockery::type('array'));

    $answer = (new ShippingMethods($session, Mockery::mock(Carrier::class)))
        ->getFromDeliveryOptions([['carrier' => 'postnl', 'deliveryType' => 'pickup', 'isPickup' => true]]);

    expect($answer)->toBe([]);
});
