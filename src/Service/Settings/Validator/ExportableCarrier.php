<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Settings\Validator;

use Magento\Framework\Phrase;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Service\Config;

/**
 * Refuses to switch on a carrier the module cannot export, so no order on it fails at label time.
 *
 * The form already renders these switches disabled. This stops a crafted post or a stale form.
 */
class ExportableCarrier implements SettingValidatorInterface
{
    public function handles(string $path): bool
    {
        $carrier = Config::getCarrierFromPath($path);

        return null !== $carrier && in_array($path, [
            Config::getCarrierPath($carrier) . Config::CARRIER_DELIVERY_ACTIVE,
            Config::getCarrierPath($carrier) . Config::CARRIER_PICKUP_ACTIVE,
        ], true);
    }

    public function validate(string $path, $value, string $scopeName, int $scopeId): ?Phrase
    {
        $carrier = Config::getCarrierFromPath($path);

        if ('1' !== (string) $value || null === $carrier || Carrier::isExportable($carrier)) {
            return null;
        }

        return __('%1 needs a module update before orders can ship with it', Carrier::humanFor($carrier));
    }
}
