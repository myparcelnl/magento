<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Settings\Blueprint;

use MyParcelNL\Magento\Model\Settings\Blueprint\Blueprint;
use MyParcelNL\Magento\Model\Settings\Blueprint\CarrierShape;
use MyParcelNL\Magento\Model\Settings\InsuranceAmountSetting;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;

/**
 * Builds the settings form for one account from its capabilities.
 *
 * Pure: it reads nothing but its arguments, so a test can build every scope's form without Magento.
 * The module lists no carrier, so a set that could not be read gets no carrier section at all and
 * the form says why.
 */
final class Generator
{
    /**
     * @param string[] $internationalMailbox carriers the account may send mailbox parcels abroad with
     */
    public static function for(
        CapabilitySet $capabilities,
        array         $internationalMailbox = [],
        ?Proposition  $proposition = null
    ): Blueprint
    {
        $sections       = [];
        $facts          = [];
        $insuranceZones = InsuranceAmountSetting::zonesFor($proposition);

        foreach ($capabilities->carriers() as $carrier) {
            $shape = CarrierShape::fromCapabilities($capabilities, $carrier);
            array_push($facts, ...$shape->facts());
            $sections[] = Catalogue::buildCarrierSection(
                $carrier,
                $shape,
                Carrier::isExportable($carrier),
                in_array($carrier, $internationalMailbox, true),
                $insuranceZones
            );
        }

        $permissive = $capabilities->isPermissive();

        array_unshift($sections, Catalogue::buildGeneralSection($permissive ? null : array_unique($facts)));

        return new Blueprint($sections, $permissive);
    }
}
