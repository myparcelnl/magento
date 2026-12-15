<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;

/**
 * The highest label amount of a carrier and package type: the collo maximum where the export sends
 * one multicollo shipment, else MAX_SEPARATE_LABELS separate shipments.
 */
final class LabelAmount
{
    /** Each separate label is its own track and shipment at export; the API sets no limit for these. */
    public const MAX_SEPARATE_LABELS = 10;

    public static function maxFor(CapabilitySet $capabilities, string $carrier, ?string $packageType): int
    {
        $colloMax = (int) $capabilities->colloMaxFor($carrier, $packageType);

        return 1 < $colloMax ? $colloMax : self::MAX_SEPARATE_LABELS;
    }
}
