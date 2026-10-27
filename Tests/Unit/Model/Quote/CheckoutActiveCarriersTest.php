<?php

declare(strict_types=1);

use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\CheckoutCarrierSettings;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DropOffSettings;
use MyParcelNL\Magento\Service\PackageTypeResolver;

/**
 * @param string[] $contracted v2 carrier names in the store's contract; empty reads permissive
 * @param string[] $switchedOn module carrier names whose delivery toggle is on
 */
function activeCarriersFor(array $contracted, array $switchedOn): array
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getBoolConfig')->andReturnUsing(static function (string $path, string $key) use ($switchedOn): bool {
        return 'delivery/active' === $key && in_array(Config::getCarrierFromPath($path . $key), $switchedOn, true);
    });

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getStoreId')->andReturn(1);
    $session = Mockery::mock(Session::class);
    $session->shouldReceive('getQuote')->andReturn($quote);

    $checkout = new Checkout(
        $config,
        Mockery::mock(CheckoutCarrierSettings::class),
        Mockery::mock(PackageTypeResolver::class),
        Mockery::mock(CartShippingRules::class),
        Mockery::mock(StoreManagerInterface::class),
        Mockery::mock(CapabilitiesLookup::class),
        storedContractFor(1, $contracted),
        Mockery::mock(StoredAccount::class),
        Mockery::mock(DropOffSettings::class),
        $session
    );

    return $checkout->getActiveCarriers();
}

it('offers a contracted carrier the SDK knows once it is switched on', function () {
    expect(activeCarriersFor(['POSTNL', 'CHEAP_CARGO'], ['postnl', 'cheapcargo']))
        ->toBe(['postnl', 'cheapcargo']);
});

it('never offers a carrier the SDK does not know, even with its toggle on', function () {
    expect(activeCarriersFor(['POSTNL', 'HOOPLA'], ['postnl', 'hoopla']))->toBe(['postnl']);
});

it('never offers a carrier the contract lacks, even with its toggle on', function () {
    expect(activeCarriersFor(['POSTNL'], ['postnl', 'gls']))->toBe(['postnl']);
});

it('offers no carrier when the contract could not be read', function () {
    expect(activeCarriersFor([], ['postnl', 'dpd']))->toBe([]);
});
