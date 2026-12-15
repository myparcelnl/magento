<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Service\ShipmentOptions\LabelAmount;

/** Multicollo carriers allow their collo maximum; the others get the module cap of separate labels. */
it('answers the label maximum per carrier and package type', function (CapabilitySet $capabilities, string $carrier, int $expected) {
    expect(LabelAmount::maxFor($capabilities, $carrier, 'package'))->toBe($expected);
})->with([
    'a multicollo carrier: its collo maximum' => [
        fn () => CapabilitySet::fromApiResults([capabilityResult(['collo' => ['max' => 20]])]), 'postnl', 20,
    ],
    'one collo: separate labels' => [
        fn () => CapabilitySet::fromApiResults([capabilityResult(['carrier' => 'DPD', 'collo' => ['max' => 1]])]), 'dpd', LabelAmount::MAX_SEPARATE_LABELS,
    ],
    'unknown, the answer was permissive: separate labels' => [
        fn () => CapabilitySet::permissive(), 'postnl', LabelAmount::MAX_SEPARATE_LABELS,
    ],
]);
