<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Rate\ResultFactory;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\ShippingMethodDetails;
use MyParcelNL\Magento\Service\Tax;
use Psr\Log\LoggerInterface;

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

    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getMagentoCarrierConfig')->andReturn('');

    // The test bootstrap stubs AbstractCarrier as an empty class, so its config flag is mocked here.
    $carrier = Mockery::mock(Carrier::class, [
        Mockery::mock(ScopeConfigInterface::class),
        Mockery::mock(ErrorFactory::class),
        Mockery::mock(LoggerInterface::class),
        Mockery::mock(Tax::class),
        $config,
        Mockery::mock(ShippingMethodDetails::class),
        Mockery::mock(ResultFactory::class),
        Mockery::mock(MethodFactory::class),
        $checkout,
    ])->makePartial();
    $carrier->shouldReceive('getConfigFlag')->with('active')->andReturn(true);

    expect($carrier->collectRates($request))->toBeFalse();
});
