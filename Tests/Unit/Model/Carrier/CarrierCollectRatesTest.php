<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\RateRequest;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Quote\Checkout;

it('offers no MyParcel rate when no carrier offers delivery options for the cart', function () {
    $quote = Mockery::mock(Quote::class);
    $item  = Mockery::mock();
    $item->shouldReceive('getQuote')->andReturn($quote);

    $request = Mockery::mock(RateRequest::class);
    $request->shouldReceive('getAllItems')->andReturn([$item]);
    $request->shouldReceive('getDestCountryId')->andReturn('NL');

    $checkout = Mockery::mock(Checkout::class);
    $checkout->shouldReceive('forQuote')->once()->with($quote)->andReturnSelf();
    $checkout->shouldReceive('hasCarrierToOffer')->once()->with('NL')->andReturn(false);

    // The test bootstrap stubs AbstractCarrier as an empty class, so its config flag is mocked here.
    $carrier = Mockery::mock(Carrier::class)->makePartial();
    $carrier->shouldReceive('getConfigFlag')->with('active')->andReturn(true);
    setPrivateProperty($carrier, 'checkout', $checkout);

    expect($carrier->collectRates($request))->toBeFalse();
});
