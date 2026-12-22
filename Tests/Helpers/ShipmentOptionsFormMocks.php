<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Model\Source\DefaultOptionsFactory;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;

/**
 * A ShipmentOptionsForm for an NL order, built through its constructor. capabilitiesProviderAnswering()
 * answers the requests; see capabilityLookupWith() for the key format and for an unseeded request.
 *
 * @param CapabilitySet|array<string,CapabilitySet> $capabilities
 * @param string[]                                   $contracted v2 carrier names in the order store's
 *                                                               stored contract; none reads permissive
 */
function createShipmentOptionsFormWith(
    $capabilities,
    array           $orderOverrides = [],
    array           $contracted = [],
    ?DefaultOptions $defaults = null,
    ?Weight         $weight = null,
    bool            $bulk = false
): ShipmentOptionsForm
{
    $order = createOrder(array_merge([
        'deliveryOptions'    => json_encode(['deliveryType' => 'standard']),
        'getShippingAddress' => createAddress(),
    ], $orderOverrides));

    if (null === $defaults) {
        // getFormCarriers() reaches these whenever an answer reports insurance, which a permissive
        // answer always does.
        $defaults = Mockery::mock(DefaultOptions::class);
        $defaults->shouldReceive('getDefaultInsurance')->andReturn(0)->byDefault();
        $defaults->shouldReceive('getDigitalStampDefaultWeight')->andReturn(0)->byDefault();
        $defaults->shouldReceive('getSavedDigitalStampWeight')->andReturn(null)->byDefault();
        // As DefaultOptions reads it: the order's stored amount, at least one.
        $stored = json_decode((string) ($orderOverrides['deliveryOptions'] ?? ''), true);
        $defaults->shouldReceive('getLabelAmount')->andReturn(max(1, (int) ($stored['labelAmount'] ?? 1)))->byDefault();
    }

    if (null === $weight) {
        $weight = Mockery::mock(Weight::class);
        $weight->shouldReceive('convertToGramsOrZero')->andReturn(0)->byDefault();
    }

    $defaultOptionsFactory = Mockery::mock(DefaultOptionsFactory::class);
    $defaultOptionsFactory->shouldReceive('create')->with(['quote' => $order])->andReturn($defaults);

    return new ShipmentOptionsForm(
        $order,
        capabilitiesProviderAnswering(
            $capabilities,
            $order->getShippingAddress() ? $order->getShippingAddress()->getCountryId() : 'NL'
        ),
        createShipmentApiProvider(createConfig(['api/key' => CAPABILITIES_TEST_API_KEY])),
        storedContractFor((int) $order->getStoreId(), $contracted),
        $defaultOptionsFactory,
        $weight,
        storedAccountAt('NL'),
        datingOn(date('Y-m-d')),
        new DigitalStampWeight(),
        $bulk
    );
}
