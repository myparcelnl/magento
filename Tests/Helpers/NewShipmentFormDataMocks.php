<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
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
 * @param int|array<string,int>                     $defaultStampWeight the configured digital stamp default weight, one
 *                                                                      for every carrier or one per carrier name
 * @param int                                       $defaultInsurance   the configured default insurance amount
 * @param string[]                                  $contracted v2 carrier names in the order store's
 *                                                              stored contract; none reads permissive
 */
function createFormDataWith(
    $capabilities,
    array $orderOverrides = [],
    int $orderWeightGrams = 0,
    $defaultStampWeight = 0,
    int $defaultInsurance = 0,
    array $contracted = []
): FormData {
    $order = createOrder(array_merge([
        'getShippingAddress' => createAddress(['getCountryId' => 'NL']),
        'deliveryOptions'    => json_encode(['deliveryType' => 'standard']),
    ], $orderOverrides));

    $defaults = Mockery::mock(DefaultOptions::class);
    $defaults->shouldReceive('getDefaultInsurance')->andReturn($defaultInsurance)->byDefault();
    $defaults->shouldReceive('getDigitalStampDefaultWeight')->andReturnUsing(
        static fn (string $carrierName): int => is_array($defaultStampWeight)
            ? $defaultStampWeight[$carrierName] ?? 0
            : $defaultStampWeight
    )->byDefault();

    $weight = Mockery::mock(Weight::class);
    $weight->shouldReceive('convertToGramsOrZero')->with((float) $order->getWeight())->andReturn($orderWeightGrams);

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

/** Get the carrier names the form offers, in form order. */
function getFormCarrierNames(FormData $formData): array
{
    return array_column($formData->getFormCarriers(), 'name');
}

/** Get the package type names the form offers for a carrier. */
function getFormPackageTypeNames(FormData $formData, string $carrier): array
{
    foreach ($formData->getFormCarriers() as $formCarrier) {
        if ($carrier === $formCarrier['name']) {
            return array_column($formCarrier['packageTypes'], 'name');
        }
    }

    return [];
}

/** Get the form's entry of one package type of a carrier, or null when the form does not offer it. */
function getFormPackageType(FormData $formData, string $carrier, string $packageType): ?array
{
    foreach ($formData->getFormCarriers() as $formCarrier) {
        foreach ($formCarrier['packageTypes'] as $entry) {
            if ($carrier === $formCarrier['name'] && $packageType === $entry['name']) {
                return $entry;
            }
        }
    }

    return null;
}

/** Get the checkbox options of a package type on the form, or null when the form does not offer it. */
function getFormOptions(FormData $formData, string $carrier, string $packageType): ?array
{
    return getFormPackageType($formData, $carrier, $packageType)['options'] ?? null;
}

/** Get the insurance field of PostNL package on the form, or null when the form shows none. */
function getPackageInsuranceField(FormData $formData): ?array
{
    return getFormPackageType($formData, 'postnl', PackageType::PACKAGE_NAME)['insurance'] ?? null;
}
