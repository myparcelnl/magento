<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use MyParcelNL\Magento\Model\Settings\Proposition;

/**
 * The fallback track & trace URL, for a barcode that has no link from the API: a shipment stored
 * before the module read that link, an Order v1 track without a shipment id, or a barcode on the order row.
 *
 * The host is the proposition's own: a Belgian account's consumer portal is not myparcel.me.
 */
class TrackTraceUrl
{
    /**
     * Build the consumer portal link for one barcode, on the host of the proposition, or of the default
     * one without a proposition. Null for a proposition without a portal host: no link beats a wrong host.
     */
    public function create(
        ?Proposition $proposition,
        string       $barcode,
        string       $postalCode,
        ?string      $countryCode = null
    ): ?string
    {
        $baseUrl = ($proposition ?? Proposition::default())->getTrackTraceUrl();

        if (null === $baseUrl) {
            return null;
        }

        // Every part is a path segment, so it is encoded: a barcode or postcode carrying a slash or
        // a quote would otherwise change the URL the admin clicks. Spaces go before the encoding,
        // or they survive as %20.
        $url = $baseUrl
            . rawurlencode($barcode)
            . '/'
            . rawurlencode(str_replace(' ', '', $postalCode));

        if ($countryCode) {
            $url .= '/' . rawurlencode($countryCode);
        }

        return $url;
    }
}
