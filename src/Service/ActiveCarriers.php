<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;

/**
 * The carriers the checkout offers for a country: those capabilities report for it that the module
 * can export, with delivery or pickup switched on. A permissive answer gives none: capabilities decide.
 */
class ActiveCarriers
{
    private Config             $config;
    private CapabilitiesLookup $capabilityLookup;

    public function __construct(Config $config, CapabilitiesLookup $capabilityLookup)
    {
        $this->config           = $config;
        $this->capabilityLookup = $capabilityLookup;
    }

    /** @return string[] module carrier names, in the order capabilities report them */
    public function forCountry(?int $storeId, string $country): array
    {
        $carriers = [];

        foreach ($this->capabilityLookup->forRequest($storeId, $country)->carriers() as $carrier) {
            if (Carrier::isExportable($carrier) && $this->isSwitchedOn($carrier, $storeId)) {
                $carriers[] = $carrier;
            }
        }

        return $carriers;
    }

    private function isSwitchedOn(string $carrier, ?int $storeId): bool
    {
        $path = Config::getCarrierPath($carrier);

        return $this->config->getBoolConfig($path, Config::CARRIER_DELIVERY_ACTIVE, $storeId)
            || $this->config->getBoolConfig($path, Config::CARRIER_PICKUP_ACTIVE, $storeId);
    }
}
