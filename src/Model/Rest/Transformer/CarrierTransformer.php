<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Rest\Transformer;

use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Sdk\Client\Generated\OrderApi\Model\Carrier as OrderApiCarrier;

class CarrierTransformer extends AbstractEnumTransformer
{
    /** Stored carrier names that have no v2 name in the SDK's carrier table. */
    private const LEGACY_NAME_MAP = [
        'bol.com' => OrderApiCarrier::BOL,
        'bol_com' => OrderApiCarrier::BOL,
        'ups'     => OrderApiCarrier::UPS_STANDARD,
    ];

    protected function getAllowableValues(): array
    {
        return OrderApiCarrier::getAllowableEnumValues();
    }

    protected function resolveFallback(string $original, string $converted, array $allowed): ?string
    {
        $v2Name = Carrier::toV2Name($original);

        if (null !== $v2Name && in_array($v2Name, $allowed, true)) {
            return $v2Name;
        }

        return self::LEGACY_NAME_MAP[$original] ?? null;
    }
}
