<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Block\Sales;

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/**
 * Human labels for new_shipment.phtml.
 *
 * Which carriers, package types and options the form offers comes from
 * {@see \MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm}.
 */
class NewShipmentForm
{
    /** The option's translated label. */
    public function labelFor(string $option): string
    {
        return (string) __(ShipmentOption::labelFor($option));
    }
}
