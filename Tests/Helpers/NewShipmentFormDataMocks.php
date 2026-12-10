<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Service\Weight;

/**
 * A FormData for an order to NL, unless $orderOverrides says otherwise. capabilityLookupWith() seeds
 * the requests; see its doc block for the key format and for what an unseeded request does.
 *
 * @param CapabilitySet|array<string,CapabilitySet> $capabilities
 * @param int                                       $orderWeightGrams what the weight service converts the order weight to
 * @param string[]                                  $contracted v2 carrier names in the order store's
 *                                                              stored contract; none reads permissive
 */
function createFormDataWith($capabilities, array $orderOverrides = [], int $orderWeightGrams = 0, array $contracted = []): FormData
{
    $order = createOrder(array_merge([
        'getShippingAddress' => createAddress(['getCountryId' => 'NL']),
        'deliveryOptions'    => json_encode(['deliveryType' => 'standard']),
    ], $orderOverrides));

    $defaults = Mockery::mock(DefaultOptions::class);
    $defaults->shouldReceive('getDefaultInsurance')->andReturn(0)->byDefault();
    $defaults->shouldReceive('getDigitalStampDefaultWeight')->andReturn(0)->byDefault();

    $weight = Mockery::mock(Weight::class);
    $weight->shouldReceive('convertToGrams')->andReturn($orderWeightGrams);

    return new FormData(
        $order,
        capabilityLookupWith(
            $capabilities,
            $order->getShippingAddress() ? $order->getShippingAddress()->getCountryId() : ''
        ),
        new DigitalStampWeight(),
        $weight,
        $defaults,
        storedContractFor((int) $order->getStoreId(), $contracted)
    );
}

function packageInsuranceField(FormData $formData): ?array
{
    foreach ($formData->getFormCarriers() as $carrier) {
        foreach ($carrier['packageTypes'] as $packageType) {
            if (\MyParcelNL\Magento\Model\Shipment\PackageType::PACKAGE_NAME === $packageType['name']) {
                return $packageType['insurance'];
            }
        }
    }

    return null;
}
