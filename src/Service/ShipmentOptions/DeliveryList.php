<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;

/**
 * The delivery list of the options modal: a "No date" group, one group per offered date and a
 * "Pickup" group, with one entry selected.
 *
 * An entry's value is "<delivery type>|<Y-m-d or empty>", the same shape the modal posts back.
 * Dates stay Y-m-d: the browser formats them in the merchant's locale.
 */
final class DeliveryList
{
    /** The "Standard, no date" entry: what an order without a choice gets. */
    public const STANDARD_VALUE = DeliveryType::STANDARD_NAME . '|';

    /**
     * The dated types the list offers from /delivery_options; pickup is a group of its own. Any other stored type is kept, never offered.
     *
     * @todo INT-1563 read the delivery type groups from the SDK.
     */
    public const CHOOSABLE = [
        DeliveryType::MORNING_NAME,
        DeliveryType::STANDARD_NAME,
        DeliveryType::EVENING_NAME,
        DeliveryType::EXPRESS_NAME,
    ];

    /**
     * Delivery types the "No date" group can hold: the API refuses morning and evening without one.
     *
     * @todo INT-1568 read this from capabilities; they give no date per delivery type yet.
     */
    private const UNDATED = [DeliveryType::STANDARD_NAME, DeliveryType::EXPRESS_NAME];

    /**
     * @param array<int,array{date:string,deliveryType:string,start:?string,end:?string}> $dated
     *        what DeliveryDates::fetchForOrder() returned; empty when $datesFailed
     * @param string[] $allowedDeliveryTypes the module delivery type names capabilities allow
     *
     * @return array{groups: array<int,array{date:?string,label:string,entries:array<int,array{value:string,deliveryType:string,date:?string,label:string,selected:bool,stored:bool}>}>, pickup: bool, warning: ?string}
     */
    public static function build(
        array           $dated,
        array           $allowedDeliveryTypes,
        DeliveryOptions $stored,
        string          $carrier,
        bool            $datesFailed
    ): array {
        $groups = ['' => self::buildUndatedEntries($allowedDeliveryTypes)];

        foreach ($dated as $possibility) {
            $type = $possibility['deliveryType'];

            if (in_array($type, self::CHOOSABLE, true) && in_array($type, $allowedDeliveryTypes, true)) {
                $groups[$possibility['date']][] = self::buildEntry($type, $possibility['date'], $possibility['start'], $possibility['end']);
            }
        }

        $storedValue = self::toValue($stored->getDeliveryType(), $stored->getDate());
        $offered     = null !== $storedValue && self::contains($groups, $storedValue);
        // Another carrier's delivery is never kept: on save, withCarrier() makes a pickup standard.
        $kept        = null !== $storedValue && ! $offered && $stored->getCarrier() === $carrier
                       && ($datesFailed || self::isKeptWhenMissing($stored));
        $pickup      = in_array(DeliveryType::PICKUP_NAME, $allowedDeliveryTypes, true);

        if ($kept) {
            [$type, $date] = explode('|', $storedValue);

            if (DeliveryType::PICKUP_NAME === $type) {
                $pickup = true;
            } else {
                $groups[$date][] = self::buildEntry($type, '' === $date ? null : $date, null, null, true);
            }
        }

        if ($pickup) {
            $groups[DeliveryType::PICKUP_NAME] = [self::buildEntry(DeliveryType::PICKUP_NAME, null, null, null)];
        }

        $selected = $offered || $kept ? $storedValue : self::getFirstValue(self::toGroups($groups, ''));

        return [
            'groups'  => self::toGroups($groups, $selected),
            'pickup'  => $pickup,
            'warning' => $datesFailed ? (string) __('MyParcel could not load the delivery dates.') : null,
        ];
    }

    /** Standard and express, each when capabilities allow it. */
    private static function buildUndatedEntries(array $allowedDeliveryTypes): array
    {
        $entries = [];

        foreach (self::UNDATED as $type) {
            if (in_array($type, $allowedDeliveryTypes, true)) {
                $entries[] = self::buildEntry($type, null, null, null);
            }
        }

        return $entries;
    }

    /** The value of the first entry the list shows; '' when the list is empty. */
    private static function getFirstValue(array $grouped): string
    {
        foreach ($grouped as $group) {
            foreach ($group['entries'] as $entry) {
                return $entry['value'];
            }
        }

        return '';
    }

    /** Pickup, same-day, early morning and unknown types stay when missing; a missing date does not. */
    private static function isKeptWhenMissing(DeliveryOptions $stored): bool
    {
        return ! in_array($stored->getDeliveryType(), self::CHOOSABLE, true);
    }

    /** A stored delivery type and date as a list value, or null without a delivery type. */
    public static function toValue(?string $type, ?string $date): ?string
    {
        if (null === $type || '' === $type) {
            return null;
        }

        if (DeliveryType::PICKUP_NAME === $type) {
            return $type . '|';
        }

        return $type . '|' . (null === $date || '' === $date ? '' : substr($date, 0, 10));
    }

    /**
     * The delivery type the modal ends up with for a built list: the selected entry when it is
     * stored or allowed, else the first entry that is; the modal JS does the same. Null when none is.
     *
     * @param string[] $allowedDeliveryTypes
     */
    public static function getUsableType(array $list, array $allowedDeliveryTypes): ?string
    {
        $first = null;

        foreach ($list['groups'] as $group) {
            foreach ($group['entries'] as $entry) {
                if (! $entry['stored'] && ! in_array($entry['deliveryType'], $allowedDeliveryTypes, true)) {
                    continue;
                }

                if ($entry['selected']) {
                    return $entry['deliveryType'];
                }

                $first = $first ?? $entry['deliveryType'];
            }
        }

        return $first;
    }

    private static function buildEntry(string $type, ?string $date, ?string $start, ?string $end, bool $stored = false): array
    {
        $label = (string) __(DeliveryType::getTitle($type));

        if (null !== $start && null !== $end) {
            $label .= ' ' . $start . '–' . $end;
        }

        return [
            'value'        => $type . '|' . (string) $date,
            'deliveryType' => $type,
            'date'         => $date,
            'label'        => $label,
            'selected'     => false,
            'stored'       => $stored,
        ];
    }

    private static function contains(array $groups, string $value): bool
    {
        foreach ($groups as $entries) {
            if (in_array($value, array_column($entries, 'value'), true)) {
                return true;
            }
        }

        return false;
    }

    /** "No date" first, then the dates in order, then "Pickup", with the one selected entry marked. */
    private static function toGroups(array $groups, string $selected): array
    {
        $undated = $groups[''] ?? [];
        $pickup  = $groups[DeliveryType::PICKUP_NAME] ?? null;
        unset($groups[''], $groups[DeliveryType::PICKUP_NAME]);
        ksort($groups);

        $result = [['date' => null, 'label' => (string) __('No date'), 'entries' => $undated]];

        foreach ($groups as $date => $entries) {
            $result[] = ['date' => (string) $date, 'label' => (string) $date, 'entries' => $entries];
        }

        if (null !== $pickup) {
            $result[] = ['date' => null, 'label' => (string) __('Pickup'), 'entries' => $pickup];
        }

        foreach ($result as &$group) {
            foreach ($group['entries'] as &$entry) {
                $entry['selected'] = $entry['value'] === $selected;
            }
        }

        return $result;
    }
}
