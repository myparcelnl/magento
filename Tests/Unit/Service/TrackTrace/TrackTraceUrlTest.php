<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Service\TrackTrace\TrackTraceUrl;

/**
 * The fallback url, for shipments stored before the module read the link from the API.
 *
 * In the proposition cases the host follows the account, not one configured value, so one build
 * serves both countries.
 */
function trackTraceUrl(string $barcode, string $postalCode, ?string $countryCode = null, ?int $propositionId = 1): ?string
{
    return (new TrackTraceUrl())->create(Proposition::forId($propositionId), $barcode, $postalCode, $countryCode);
}

it('strips spaces from the postal code', function () {
    expect(trackTraceUrl('3STBJG123456789', '2131 BC', 'NL'))
        ->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL');
});

it('omits the country code when none is given', function () {
    expect(trackTraceUrl('3STBJG123456789', '2131BC'))
        ->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC');
});

it('treats an empty country code as absent', function () {
    expect(trackTraceUrl('3STBJG123456789', '2131BC', ''))
        ->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC');
});

it('answers the belgian portal for a belgian account', function () {
    expect(trackTraceUrl('3STBJG123456789', '2000', 'BE', 3))
        ->toBe('https://sendmyparcel.me/track-trace/3STBJG123456789/2000/BE');
});

it('answers the portal of the default proposition without a listed proposition', function (?int $propositionId) {
    expect(trackTraceUrl('3STBJG123456789', '2131BC', 'NL', $propositionId))
        ->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL');
})->with([
    'no proposition'       => [null],
    'unlisted proposition' => [99],
]);

it('constructs no url for a proposition without a portal host', function () {
    expect(trackTraceUrl('3STBJG123456789', '00100', 'IT', 6))->toBeNull();
});

/*
 * Injection cases. Every part is a path segment, so a payload in one must not be able to end the
 * segment, add an attribute, or swap the scheme.
 */

it('does not let a postcode break out of the href attribute', function () {
    expect(trackTraceUrl('3STBJG123456789', '1411"><svg/onload=alert(31337)>', 'DE'))
        ->not->toContain('<svg')
        ->not->toContain('"><');
});

it('does not let a postcode inject a javascript scheme into the href', function () {
    expect(trackTraceUrl('3STBJG123456789', '1411" href="javascript:alert(1)', 'DE'))
        ->not->toContain('javascript:')
        ->toContain('1411%22href%3D%22javascript%3Aalert%281%29');
});

it('encodes a barcode payload as well', function () {
    expect(trackTraceUrl('<img src=x onerror=alert(1)>', '2131BC', 'NL'))
        ->toBe('https://myparcel.me/track-trace/%3Cimg%20src%3Dx%20onerror%3Dalert%281%29%3E/2131BC/NL');
});
