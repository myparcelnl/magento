<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Export\OrderExportOptions;

/** Precedence only: what the order stored, else package, as DefaultOptions answers. */
function packageTypeOf(array $stored): int
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);

    return createOrderExportOptions([], $stored, $defaultOptions)->packageTypeToShip();
}

it('takes the package type the order stored', function () {
    $result = packageTypeOf(['packageType' => 'digital_stamp']);

    expect($result)->toBe(PackageType::DIGITAL_STAMP);
});

it('falls through to package when the order stored none', function () {
    $result = packageTypeOf([]);

    expect($result)->toBe(PackageType::PACKAGE);
});

it('leaves a pickup on the type the precedence resolved, rather than forcing a package', function () {
    $result = packageTypeOf(['packageType' => 'mailbox', 'isPickup' => true]);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('bounds the insurance by the package type when the order stored none', function () {
    // Package caps at EUR 500 where mailbox caps at EUR 1000; the stored options hold no type.
    $capabilities = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => capabilityOptions(['insurance' => insuranceBounds(0, 100000)])]),
        capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => capabilityOptions(['insurance' => insuranceBounds(0, 50000)])]),
    ]);

    $defaultOptions = Mockery::mock(DefaultOptions::class);
    // What the real DefaultOptions answers for an order that stored no type.
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);
    $defaultOptions->shouldReceive('getDefaultInsurance')->andReturn(900);

    $options = createOrderExportOptions([], ['carrier' => 'postnl', 'deliveryType' => 'standard'], $defaultOptions, [], 'NL', $capabilities);

    expect($options->sdkShipmentOptions()->getInsurance()->getAmount())->toBe(50000);
});

it('reads an empty delivery options column as no choice, rather than failing to parse it', function () {
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getCarrierName')->andReturn('postnl');

    $options = new OrderExportOptions(
        orderShipmentOptionsObjectManager(createConfig()),
        createOrder(['deliveryOptions' => '']),
        $defaultOptions
    );

    expect($options->deliveryOptionsToShip()->getCarrier())->toBe('postnl');
});
