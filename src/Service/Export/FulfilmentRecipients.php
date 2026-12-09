<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Sdk\Helper\SplitStreet;
use MyParcelNL\Sdk\Model\Recipient;
use RuntimeException;

/** Builds the shipping and billing recipients of a PPS order from its Magento addresses. */
class FulfilmentRecipients
{
    private RecipientFields $recipientFields;

    public function __construct(RecipientFields $recipientFields)
    {
        $this->recipientFields = $recipientFields;
    }

    /**
     * Get the invoice recipient from the billing address.
     *
     * @throws RuntimeException when the order has no billing address to invoice
     */
    public function getBillingRecipient(Order $magentoOrder): Recipient
    {
        $billingAddress = $magentoOrder->getBillingAddress();

        if (! $billingAddress) {
            throw new RuntimeException((string) __('this order has no billing address, so it cannot be exported'));
        }

        return $this->createRecipientFrom($billingAddress)
                    ->setStreet(implode(' ', $billingAddress->getStreet() ?? []));
    }

    /**
     * Get the fields both recipients share, each from its own address, without the street: billing joins
     * its street lines, shipping splits them.
     *
     * @param \Magento\Sales\Model\Order\Address $address
     */
    private function createRecipientFrom($address): Recipient
    {
        return (new Recipient())
            ->setCc($address->getCountryId())
            ->setCity($address->getCity())
            ->setCompany($address->getCompany())
            ->setEmail($address->getEmail())
            ->setPerson($this->recipientFields->person($address))
            ->setPhone($address->getTelephone())
            ->setPostalCode($this->recipientFields->postalCode($address))
            ->setRegion($this->recipientFields->state($address));
    }

    /**
     * Get the delivery recipient from the shipping address, with the street split into its parts.
     *
     * The first country SplitStreet takes is the carrier's, which picks the split rule; the second
     * is the destination's.
     *
     * @throws RuntimeException when the order has no shipping address
     */
    public function getShippingRecipient(Order $magentoOrder, ?string $carrier): Recipient
    {
        $shippingAddress = $magentoOrder->getShippingAddress();

        if (! $shippingAddress) {
            throw new RuntimeException((string) __('this order has no shipping address, so it cannot be exported'));
        }

        $country     = $shippingAddress->getCountryId();
        $streetParts = SplitStreet::splitStreet(
            implode(' ', $shippingAddress->getStreet() ?? []),
            Carrier::localCountryCodeFor($carrier),
            $country
        );

        return $this->createRecipientFrom($shippingAddress)
                    ->setStreet($streetParts->getStreet())
                    ->setNumber((string) $streetParts->getNumber())
                    ->setNumberSuffix((string) $streetParts->getNumberSuffix())
                    ->setBoxNumber((string) $streetParts->getBoxNumber());
    }
}
