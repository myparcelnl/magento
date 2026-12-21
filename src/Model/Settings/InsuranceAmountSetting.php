<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Settings;

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * The insurance cap settings: which zones an account sets a cap for, which zone a destination falls
 * in, and which carrier a cap's config path configures.
 *
 * Contract definitions have no country, so the zone carries no bound of its own. Only the carrier does.
 */
class InsuranceAmountSetting
{
    /**
     * Belgium has a zone of its own only for an account at home in NL.
     *
     * @todo INT-1568 read the zones from the API; capabilities have no zone split yet.
     */
    private const ZONES_AT_HOME_IN_NL = ['local', 'belgium', 'eu', 'row'];
    private const ZONES               = ['local', 'eu', 'row'];

    /** A store without a listed proposition has the zones of the default one. */
    public static function zonesFor(?Proposition $proposition): array
    {
        return CountryCodes::CC_NL === ($proposition ?? Proposition::default())->getCountryCode()
            ? self::ZONES_AT_HOME_IN_NL
            : self::ZONES;
    }

    /** Get the cap field a destination reads. No destination is the account's own country. */
    public static function fieldFor(?string $destination, ?Proposition $proposition): string
    {
        $proposition = $proposition ?? Proposition::default();
        $home        = $proposition->getCountryCode();

        if (null === $destination || $home === $destination) {
            $zone = 'local';
        } elseif (CountryCodes::CC_BE === $destination && in_array('belgium', self::zonesFor($proposition), true)) {
            $zone = 'belgium';
        } else {
            $zone = in_array($destination, CountryCodes::EU_COUNTRIES, true) ? 'eu' : 'row';
        }

        return self::fieldOf($zone);
    }

    public static function fieldOf(string $zone): string
    {
        return "insurance_{$zone}_amount";
    }

    /** Get the carrier whose insurance this path configures, or null for any other path. */
    public static function carrierFor(string $path): ?string
    {
        $segments = explode('/', $path);

        if (! in_array(end($segments), array_map([self::class, 'fieldOf'], self::ZONES_AT_HOME_IN_NL), true)) {
            return null;
        }

        return Config::getCarrierFromPath($path);
    }
}
