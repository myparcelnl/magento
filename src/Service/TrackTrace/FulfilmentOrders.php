<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use MyParcelNL\Sdk\Collection\Fulfilment\OrderCollection;

/** Reads an account's orders from the Order v1 API; a service, because OrderCollection::query() is static. */
class FulfilmentOrders
{
    /**
     * Get the orders of the account of this API key from the Order v1 API.
     *
     * @throws \MyParcelNL\Sdk\Exception\AccountNotActiveException
     * @throws \MyParcelNL\Sdk\Exception\ApiException
     * @throws \MyParcelNL\Sdk\Exception\MissingFieldException
     */
    public function query(string $apiKey): OrderCollection
    {
        return OrderCollection::query($apiKey);
    }
}
