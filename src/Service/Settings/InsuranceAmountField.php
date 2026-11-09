<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Settings;

use MyParcelNL\Magento\Model\Settings\InsuranceAmountSetting;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Settings;

/**
 * One insurance amount setting as a number field bounded by the account's contract.
 *
 * The range is per account and scope, so it is emitted at render time, not fixed in the Catalogue.
 * It has no zone, because contract definitions carry no country; ShipmentOptionsResolver clamps per
 * destination. With no range, the field still accepts a number and insurance stays on.
 */
class InsuranceAmountField
{
    private ContractDefinitions $contractDefinitions;
    private Settings            $settings;
    private Config              $config;

    public function __construct(ContractDefinitions $contractDefinitions, Settings $settings, Config $config)
    {
        $this->contractDefinitions = $contractDefinitions;
        $this->settings            = $settings;
        $this->config              = $config;
    }

    /** Get the HTML id of the field, from its config path. */
    public function getFieldHtmlId(string $path): string
    {
        return str_replace('/', '_', $path);
    }

    /** Get the form name of the field, as config[<path>]. */
    public function getFieldName(string $path): string
    {
        return sprintf('config[%s]', $path);
    }

    /** Get the value stored at the scope, or ''. */
    public function getValue(string $path, string $scopeName, int $scopeId): string
    {
        return (string) ($this->config->getScopedConfig($path, $scopeName, $scopeId) ?? '');
    }

    /** Check whether the field inherits its value at the scope, as dynamic_settings.phtml does for its controls. */
    public function isInherited(string $path, string $scopeName, int $scopeId): bool
    {
        return ! $this->settings->hasOwnValue($path, $scopeName, $scopeId);
    }

    /** Get the insurance range of the carrier of the path, or null when none resolves. */
    public function getRange(string $path, string $scopeName, int $scopeId): ?InsuranceRange
    {
        $carrier = InsuranceAmountSetting::carrierFor($path);

        if (null === $carrier) {
            return null;
        }

        // Same lookup Validator\InsuranceAmount uses, so what this field states is what the save enforces.
        return $this->contractDefinitions->insuranceRangeFor($carrier, $scopeName, $scopeId);
    }

    /**
     * Get the Magento validation classes for the range; without a range the field validates as a plain number.
     *
     * For optional insurance the span starts at zero; the save observer refuses the gap below the
     * minimum, because `validate-number-range` can express only one span.
     */
    public function getValidationClass(?InsuranceRange $range): string
    {
        $classes = 'validate-number validate-zero-or-greater';

        if (null !== $range) {
            $classes .= sprintf(
                ' validate-number-range number-range-%d-%d',
                $range->lowestAccepted(),
                $range->max()
            );
        }

        return $classes;
    }

    /** Get the note that states the range beside the field. */
    public function getNote(?InsuranceRange $range): string
    {
        if (null === $range) {
            return (string) __(
                'The permitted range could not be retrieved, so any amount is accepted here and MyParcel decides. Enter 0 to switch insurance off.'
            );
        }

        return $range->note();
    }
}
