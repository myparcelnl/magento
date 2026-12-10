<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Settings;

use MyParcelNL\Magento\Model\Shipment\Carrier;

/**
 * The carriers an account may send a mailbox parcel abroad with, read from its general settings.
 *
 * The API sends `postnl_mailbox_international`. This reader takes every `{carrier}_mailbox_international`
 * key and derives the carrier the way Carrier::fromV2Name() does; a prefix the SDK does not know is
 * ignored. The stored row holds only the keys of the SDK's GeneralSettings, so a flag for another
 * carrier reaches this reader only after the SDK adds it.
 */
final class InternationalMailbox
{
    private const SUFFIX = '_mailbox_international';

    /**
     * @param  array<string, mixed> $generalSettings the stored `account.general_settings`
     * @return string[] module carrier names whose flag is on
     */
    public static function carriersIn(array $generalSettings): array
    {
        $carriers = [];

        foreach ($generalSettings as $key => $value) {
            $key    = (string) $key;
            $prefix = substr($key, 0, -strlen(self::SUFFIX));

            // Read as the SDK's GeneralSettings reads its booleans.
            if (! $value || '' === $prefix || self::SUFFIX !== substr($key, -strlen(self::SUFFIX))) {
                continue;
            }

            $carrier = Carrier::fromV2Name($prefix);

            if (null !== Carrier::toV2Name($carrier)) {
                $carriers[] = $carrier;
            }
        }

        return $carriers;
    }
}
