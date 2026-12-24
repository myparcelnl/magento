<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Export\RecipientFields;
use RuntimeException;

/**
 * The query fields `/delivery_options` and `/pickup_locations` take for an order's shipping address.
 *
 * The postal code and the street come from RecipientFields, so the query and the export agree.
 */
class ShippingAddressQuery
{
    private StoredAccount   $storedAccount;
    private RecipientFields $recipientFields;

    public function __construct(StoredAccount $storedAccount, RecipientFields $recipientFields)
    {
        $this->storedAccount   = $storedAccount;
        $this->recipientFields = $recipientFields;
    }

    /**
     * @return array{cc:string,postal_code:string,number:string,city:string,street:string,platform:string}
     * @throws RuntimeException when the order has no shipping address
     */
    public function buildForOrder(Order $order): array
    {
        $address = $order->getShippingAddress();

        if (null === $address) {
            throw new RuntimeException('the order has no shipping address');
        }

        $storeId = (int) $order->getStoreId();
        $street  = $this->recipientFields->splitStreet($address, $this->storedAccount->homeCountryForStore($storeId));

        return [
            'cc'          => (string) $address->getCountryId(),
            'postal_code' => $this->recipientFields->postalCode($address),
            'number'      => (string) $street->getNumber(),
            'city'        => (string) $address->getCity(),
            'street'      => $street->getStreet(),
            'platform'    => $this->storedAccount->getPropositionNameForStore($storeId),
        ];
    }
}
