<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\PriceDeliveryOptionsView;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\CheckoutCarrierSettings;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\DropOffSettings;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Tax;

/**
 * A Config mock for the checkout prices: only $carrier is active, with every delivery type and option on.
 *
 * @param array<string, float>  $floatConfig  fees by key, such as 'pickup/fee'
 * @param array<string, string> $configValues raw values by a part of the full path
 */
function checkoutPriceConfig(bool $totalView, array $floatConfig = [], array $configValues = [], string $carrier = 'postnl'): Config
{
    $carrierPath = Config::getCarrierPath($carrier);

    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getBoolConfig')->andReturnUsing(static fn ($path) => $carrierPath === $path)->byDefault();
    $config->shouldReceive('getFloatConfig')->andReturnUsing(static fn ($path, $key) => $floatConfig[$key] ?? 0.0)->byDefault();
    $config->shouldReceive('getTimeConfig')->andReturn('')->byDefault();
    $config->shouldReceive('getDefaultCarrierName')->andReturn($carrier)->byDefault();
    $config->shouldReceive('getConfigValue')->andReturnUsing(static function ($path) use ($totalView, $configValues) {
        if (false !== strpos((string) $path, 'delivery_options_prices')) {
            return $totalView ? PriceDeliveryOptionsView::TOTAL : PriceDeliveryOptionsView::SURCHARGE;
        }

        foreach ($configValues as $part => $value) {
            if (false !== strpos((string) $path, $part)) {
                return $value;
            }
        }

        return null;
    })->byDefault();

    return $config;
}

/**
 * A PackageTypeResolver that resolves package, offers every package type the capabilities allow
 * and finds every cart light enough for a mailbox. Override a method for one test.
 *
 * @return PackageTypeResolver|Mockery\MockInterface
 */
function packageTypeResolverMock(): PackageTypeResolver
{
    $resolver = Mockery::mock(PackageTypeResolver::class);
    $resolver->shouldReceive('resolve')->andReturn(PackageType::PACKAGE_NAME)->byDefault();
    $resolver->shouldReceive('getCandidates')->andReturnUsing(static function (array $allowed): PackageTypeCandidates {
        $candidates = PackageTypeCandidates::createEmpty();

        foreach (array_keys(array_filter($allowed)) as $packageTypeName) {
            $candidates = $candidates->extendWith($packageTypeName);
        }

        return $candidates;
    })->byDefault();
    $resolver->shouldReceive('fitsMailboxWeight')->andReturn(true)->byDefault();

    return $resolver;
}

/**
 * Create CartShippingRules for a cart that forces $forced, hides nothing and allows no priority
 * delivery. Override a method for one test.
 *
 * @param string[] $forced
 * @return CartShippingRules|Mockery\MockInterface
 */
function cartShippingRulesMock(array $forced = []): CartShippingRules
{
    $cartRules = Mockery::mock(CartShippingRules::class);
    $cartRules->shouldReceive('getForcedCheckoutOptions')->andReturn($forced)->byDefault();
    $cartRules->shouldReceive('hidesDeliveryOptions')->andReturn(false)->byDefault();
    $cartRules->shouldReceive('allowsPriorityDelivery')->andReturn(false)->byDefault();
    $cartRules->shouldReceive('forcesAgeCheck')->andReturn(in_array(ShipmentOption::AGE_CHECK, $forced, true))->byDefault();

    return $cartRules;
}

/** The real CheckoutCarrierSettings for a cart without products; returns the settings of one carrier. */
function checkoutCarrierSettings(Config $config, Tax $tax, DeliveryCosts $deliveryCosts, Quote $quote, string $carrier = 'postnl'): array
{
    $carrierSettings = new CheckoutCarrierSettings(
        $tax,
        $config,
        $deliveryCosts,
        packageTypeResolverMock(),
        cartShippingRulesMock(),
        capabilityLookupWith(CapabilitySet::permissive(), 'NL'),
        new DropOffSettings($config)
    );

    return $carrierSettings->getCarrierSettings($quote, 1, PackageType::PACKAGE_NAME, 'NL', [$carrier])[$carrier];
}
