<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use MyParcelNL\Sdk\Helper\SplitStreet;
use MyParcelNL\Sdk\Model\FullStreet;

/**
 * The recipient fields both export paths read from a Magento address, so a label and an Order v1
 * order of the same order name the same person at the same postal code.
 */
class RecipientFields
{
    /** The full name as the address shows it: prefix, first, middle and last name, suffix. */
    public function person($address): string
    {
        return trim((string) $address->getName());
    }

    /**
     * The street lines split into street, number, suffix and box number. The account's home country
     * picks the split rule; the destination is the address's country.
     */
    public function splitStreet($address, string $localCountry): FullStreet
    {
        return SplitStreet::splitStreet(
            implode(' ', $address->getStreet() ?? []),
            $localCountry,
            (string) $address->getCountryId()
        );
    }

    /** The postal code without whitespace. */
    public function postalCode($address): string
    {
        return (string) preg_replace('/\s+/', '', (string) $address->getPostcode());
    }

    /** Get the region code when it has two letters, the only length the API takes as a state. */
    public function state($address): ?string
    {
        $regionCode = (string) $address->getRegionCode();

        return 2 === strlen($regionCode) ? $regionCode : null;
    }
}
