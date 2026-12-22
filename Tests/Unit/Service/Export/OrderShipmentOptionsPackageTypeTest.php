<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Export\OrderShipmentOptions;

/** Precedence only: what the order stored, then the default type. $chosen is what DefaultOptions answers as on. */
function packageTypeOf(array $stored, int $fallbackType = PackageType::PACKAGE, array $chosen = []): int
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn($fallbackType);

    return createOrderShipmentOptions($chosen, $stored, $defaultOptions)->packageType();
}

it('takes the package type the order stored', function () {
    $result = packageTypeOf(['packageType' => 'digital_stamp']);

    expect($result)->toBe(PackageType::DIGITAL_STAMP);
});

it('falls through to package when the order stored none', function () {
    $result = packageTypeOf([]);

    expect($result)->toBe(PackageType::PACKAGE);
});

it('falls through to the default package type when the order stored none', function () {
    expect(packageTypeOf([], PackageType::MAILBOX))->toBe(PackageType::MAILBOX);
});

it('keeps the stored package type when an age check applies', function () {
    // Whether a mailbox can carry an age check is the account's answer, asked at checkout.
    $result = packageTypeOf(['packageType' => 'mailbox'], PackageType::PACKAGE, [ShipmentOption::AGE_CHECK => true]);

    expect($result)->toBe(PackageType::MAILBOX);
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

    $options = createOrderShipmentOptions([], ['carrier' => 'postnl', 'deliveryType' => 'standard'], $defaultOptions, [], 'NL', $capabilities);

    expect($options->resolved()->getInsurance())->toBe(500);
});

it('reads an empty delivery options column as no choice, rather than failing to parse it', function () {
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getCarrierName')->andReturn('postnl');

    $objectManager = Mockery::mock(Magento\Framework\ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')
        ->with(Magento\Framework\Serialize\Serializer\Json::class)
        ->andReturn(new Magento\Framework\Serialize\Serializer\Json());
    $objectManager->shouldReceive('get')->with(\MyParcelNL\Magento\Service\Dating::class)->andReturn(datingOn(date('Y-m-d')));

    $options = new OrderShipmentOptions($objectManager, createOrder(['deliveryOptions' => '']), $defaultOptions);

    expect($options->deliveryOptions()->getCarrier())->toBe('postnl');
});
