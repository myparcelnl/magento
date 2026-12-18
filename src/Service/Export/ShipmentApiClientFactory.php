<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use MyParcelNL\Sdk\Client\Generated\CoreApi\Api\ShipmentApi;
use MyParcelNL\Sdk\Services\CoreApi\ShipmentApiFactory;

/**
 * Makes an SDK ShipmentApi client: an injectable wrapper around the static ShipmentApiFactory::make().
 *
 * Call it only from ShipmentApiProvider, which refuses an empty key first: the SDK reads the
 * environment for one.
 *
 * @TODO INT-2126: inject an HttpClientInterface into make() and test the sent headers with MockHttpClient.
 */
class ShipmentApiClientFactory
{
    /** @param array<string, string> $headers sent on every request */
    public function create(string $apiKey, string $userAgent, array $headers): ShipmentApi
    {
        return ShipmentApiFactory::make($apiKey, null, $userAgent, $headers);
    }
}
