<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Shipment;

use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\CapabilitiesOptionsV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefTypesIntBoolean;
use MyParcelNL\Sdk\Model\Shipment\ShipmentOptions as SdkShipmentOptions;
use MyParcelNL\Sdk\Services\Mapping\ShipmentOptionMapper;

/**
 * Shipment option and extra option keys, and the facts the module owns about each option.
 *
 * These strings are config path segments and are stored on orders, so renaming one to match the
 * API's own vocabulary would break existing installs. See docs/sdk-v11.md for the API mapping.
 */
class ShipmentOption
{
    public const AGE_CHECK          = 'age_check';
    public const HIDE_SENDER        = 'hide_sender';
    public const INSURANCE          = 'insurance';
    public const LARGE_FORMAT       = 'large_format';
    public const ONLY_RECIPIENT     = 'only_recipient';
    public const PRINTERLESS_RETURN = 'printerless_return';
    public const RETURN             = 'return';
    public const SAME_DAY_DELIVERY  = 'same_day_delivery';
    public const SIGNATURE          = 'signature';
    public const COLLECT            = 'collect';
    public const RECEIPT_CODE       = 'receipt_code';
    public const PRIORITY_DELIVERY  = 'priority_delivery';
    public const FRESH_FOOD         = 'fresh_food';
    public const FROZEN             = 'frozen';

    // The shipment field names; capabilities v2 call them additionalInsurance and deliverAtPostalPoint.
    public const EXTRA_ASSURANCE          = 'extra_assurance';
    public const DROP_OFF_AT_POSTAL_POINT = 'drop_off_at_postal_point';

    /**
     * The yes/no facts having() takes; a missing one is false. toggle: a yes/no option of the shipment,
     * resolved and sent on every export, stored on the order, and shown when capabilities cannot be
     * read. checkout: in the widget, with a fee. fromPrice: a From price field under the Automate
     * toggle. fromPriceTooltip: that field gets the order total tooltip. mailbox: set in the mailbox
     * group.
     */
    private const FLAGS = ['toggle', 'checkout', 'fromPrice', 'fromPriceTooltip', 'mailbox'];

    /**
     * The text facts fact() takes; a missing one is null. Each is English and an i18n msgid. label: the
     * option's name. settingsLabel: replaces label in the settings form. tooltip: on the Automate toggle.
     */
    private const TEXTS = ['label', 'settingsLabel', 'tooltip'];

    /** Options the export fills with an amount of its own; it sends every other option as on/off. */
    private const AMOUNT_OPTIONS = [self::INSURANCE];

    /** @var array<string,string[]> having() per flag */
    private static $having = [];

    /** @var array<string,string> toV2Name() per name */
    private static $v2Names = [];

    /**
     * What the module knows about an option that capabilities do not say, one row per option. An option
     * that capabilities offer needs no row. The row order is the order of every option list.
     *
     * The facts are the module's own: settings, fees, labels. Which carrier and package type offer an
     * option comes from capabilities, never from a row.
     */
    public const DEFINITIONS
        = [
            self::SIGNATURE                => [
                'toggle'           => true,
                'checkout'         => true,
                'fromPrice'        => true,
                'fromPriceTooltip' => true,
                'label'            => 'Signature on receipt',
            ],
            self::RECEIPT_CODE             => [
                'toggle'    => true,
                'checkout'  => true,
                'fromPrice' => true,
                'label'     => 'Receipt code',
            ],
            self::ONLY_RECIPIENT           => [
                'toggle'           => true,
                'checkout'         => true,
                'fromPrice'        => true,
                'fromPriceTooltip' => true,
                'label'            => 'Only recipient',
            ],
            self::RETURN                   => [
                'toggle'           => true,
                'fromPrice'        => true,
                'fromPriceTooltip' => true,
                'label'            => 'Return if no answer',
            ],
            self::LARGE_FORMAT             => [
                'toggle'           => true,
                'fromPrice'        => true,
                'fromPriceTooltip' => true,
                'label'            => 'Large package',
                'settingsLabel'    => 'Large format',
            ],
            self::COLLECT                  => [
                'toggle'    => true,
                'fromPrice' => true,
                'label'     => 'Collect package',
            ],
            self::AGE_CHECK                => [
                'toggle'  => true,
                'label'   => 'Age check 18+',
                'tooltip' => 'The age check is intended for parcel shipments for which the recipient must show 18+ by means of a proof of identity. With this shipping option Signature on receipt and Only recipient are included. The age 18+ is further excluded from the delivery options morning and evening delivery.',
            ],
            self::HIDE_SENDER              => [
                'toggle'  => true,
                'label'   => 'Hide sender',
                'tooltip' => 'Activating the \'hide sender\' option will remove the name and address of the sender from the label',
            ],
            self::FRESH_FOOD               => [
                'toggle'    => true,
                'fromPrice' => true,
                'label'     => 'Fresh food',
            ],
            self::FROZEN                   => [
                'toggle'    => true,
                'fromPrice' => true,
                'label'     => 'Frozen',
            ],
            self::PRIORITY_DELIVERY        => [
                'toggle'  => true,
                'mailbox' => true,
                'label'   => 'Priority delivery',
            ],
            self::SAME_DAY_DELIVERY        => [
                'label' => 'Same day delivery',
            ],
            self::PRINTERLESS_RETURN       => [
                'label'  => 'Printerless return',
            ],
            self::EXTRA_ASSURANCE          => [
                'label' => 'Additional insurance',
            ],
            self::DROP_OFF_AT_POSTAL_POINT => [
                'label' => 'Drop off at a postal point',
            ],
        ];

    /**
     * The options whose row sets a yes/no fact, in row order.
     *
     * @return string[]
     */
    public static function having(string $flag): array
    {
        if (! in_array($flag, self::FLAGS, true)) {
            throw new \InvalidArgumentException("Unknown shipment option fact '$flag'");
        }

        return self::$having[$flag] ??= array_keys(
            array_filter(self::DEFINITIONS, static fn(array $row): bool => $row[$flag] ?? false)
        );
    }

    /**
     * Get the fee path of each option with a checkout or mailbox fee, under the carrier's config path.
     *
     * @return array<string, string> option => fee path
     */
    public static function feePaths(): array
    {
        $paths = [];

        foreach (['delivery' => 'checkout', 'mailbox' => 'mailbox'] as $group => $flag) {
            foreach (self::having($flag) as $option) {
                $paths[$option] = "$group/{$option}_fee";
            }
        }

        return $paths;
    }

    /**
     * Put options in row order; an option without a row keeps its place after them.
     *
     * @param  string[] $options
     * @return string[]
     */
    public static function ordered(array $options): array
    {
        $known = array_values(array_intersect(array_keys(self::DEFINITIONS), $options));

        return array_merge($known, array_values(array_diff($options, $known)));
    }

    /** A text fact of an option, or null when its row does not set it. */
    public static function fact(string $option, string $text): ?string
    {
        if (! in_array($text, self::TEXTS, true)) {
            throw new \InvalidArgumentException("Unknown shipment option fact '$text'");
        }

        return self::DEFINITIONS[$option][$text] ?? null;
    }

    /** An option without a label reads as its name, so `no_tracking` is "No tracking". */
    public static function labelFor(string $option): string
    {
        return self::fact($option, 'label') ?? ucfirst(str_replace('_', ' ', $option));
    }

    /**
     * Options a cart can force on, by a product value or else the carrier's default option. The
     * checkout drops a package type that cannot carry one. Priority delivery is not here: it is a
     * mailbox option.
     *
     * @var string[]
     */
    public const FORCED_OPTIONS = [self::AGE_CHECK];

    /**
     * Options the API accepts on some delivery types only. The module does not ask capabilities per
     * delivery type yet; the checkout does not use this list, because it builds one config per carrier
     * before the customer picks a delivery type.
     *
     * @var array<string,string[]>
     */
    public const LIMIT_DELIVERY_TYPE = [self::RECEIPT_CODE => [DeliveryType::STANDARD_NAME]];

    /**
     * Whether the option may be set alongside this delivery type. A missing delivery type counts as
     * standard, so an order stored without one keeps working; an unknown one allows no limited option.
     */
    public static function allowedForDeliveryType(string $option, ?string $deliveryType): bool
    {
        $allowed = self::LIMIT_DELIVERY_TYPE[$option] ?? null;

        if (null === $allowed) {
            return true;
        }

        return in_array($deliveryType ?? DeliveryType::DEFAULT_NAME, $allowed, true);
    }

    /** A snake_case module name. Request input that is not one is dropped, never guessed at. */
    public static function isOptionName($value): bool
    {
        return is_string($value) && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $value);
    }

    /** Module option name to the camelCase key a capabilities response uses. The SDK names the aliases. */
    public static function toV2Name(string $name): string
    {
        if (! isset(self::$v2Names[$name])) {
            $property = (new ShipmentOptionMapper())->v2PropertyFromName($name);

            self::$v2Names[$name] = null === $property
                ? lcfirst(str_replace('_', '', ucwords($name, '_')))
                : CapabilitiesOptionsV2::attributeMap()[$property];
        }

        return self::$v2Names[$name];
    }

    /**
     * A capabilities response key back to the module name: an option with a row, or a field of the SDK
     * shipment model, by its v2 name; any other by snake_case.
     */
    public static function fromV2Name(string $v2Name): string
    {
        foreach (array_merge(array_keys(self::DEFINITIONS), array_keys(SdkShipmentOptions::openAPITypes())) as $name) {
            if (self::toV2Name($name) === $v2Name) {
                return $name;
            }
        }

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $v2Name));
    }

    /** Whether the export fills the option with an amount of its own, not on/off. */
    public static function isAmount(string $option): bool
    {
        return in_array($option, self::AMOUNT_OPTIONS, true);
    }

    /**
     * Whether the export can send the option: an amount it fills itself, or an on/off field of the shipment
     * that the SDK maps (not `tracked`, which noTracking replaces).
     */
    public static function isSendable(string $option): bool
    {
        if (null === (new ShipmentOptionMapper())->v2PropertyFromName($option)) {
            return false;
        }

        return self::isAmount($option)
            || RefTypesIntBoolean::class === ltrim(SdkShipmentOptions::openAPITypes()[$option] ?? '', '\\');
    }
}
