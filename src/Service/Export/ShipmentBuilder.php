<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment as MagentoShipment;
use Magento\Sales\Model\Order\Shipment\Track;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Model\Shipment\BuiltShipment;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefShipmentPickup;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentPostShipmentsRequestV11DataShipmentsInnerGeneralSettings as GeneralSettings;
use MyParcelNL\Sdk\Helper\SplitStreet;
use MyParcelNL\Sdk\Model\Shipment\Shipment;
use MyParcelNL\Sdk\Services\CountryService;

/**
 * Turns one Magento shipment track into a v11 Shipment, paired with its track and API key.
 *
 * Carrier, package type and the option set come from OrderShipmentOptions, which the fulfilment
 * path shares. What is decided here is what only a label needs: the weight of these shipment items,
 * the recipient array and the pickup model. A shipment that cannot be built fails on its own, and
 * the caller names the order. An unknown stored carrier fails the shipment; it is never replaced.
 */
class ShipmentBuilder
{
    private ObjectManagerInterface    $objectManager;
    private Weight                    $weight;
    private DefaultOptions            $defaultOptions;
    private ShipmentApiProvider       $apiProvider;
    private ShipmentValidator         $validator;
    private CustomsDeclarationBuilder $customsBuilder;
    private StoredAccount             $storedAccount;
    private RecipientFields           $recipientFields;
    private CountryService            $countryService;

    /** @var array<string,OrderShipmentOptions> by shipment and option set; a multicollo order asks per collo */
    private array $shipmentOptions = [];

    public function __construct(ObjectManagerInterface $objectManager, Order $order)
    {
        $this->objectManager  = $objectManager;
        $this->weight         = $objectManager->get(Weight::class);
        $this->apiProvider    = $objectManager->get(ShipmentApiProvider::class);
        $this->validator      = $objectManager->get(ShipmentValidator::class);
        $this->customsBuilder = $objectManager->get(CustomsDeclarationBuilder::class);
        $this->recipientFields = $objectManager->get(RecipientFields::class);
        $this->storedAccount  = $objectManager->get(StoredAccount::class);
        $this->countryService = $objectManager->get(CountryService::class);
        $this->defaultOptions = new DefaultOptions($order);
    }

    /**
     * Resolved once per shipment and option set, not once per collo: each instance re-reads the
     * order's delivery options and, for a label description that names a product, its items.
     *
     * Keyed on the options too: the New Shipment form can hand a different set for one shipment.
     */
    private function shipmentOptionsFor(MagentoShipment $magentoShipment, array $options): OrderShipmentOptions
    {
        $key = spl_object_id($magentoShipment) . '|' . json_encode($options);

        return $this->shipmentOptions[$key] ?? $this->shipmentOptions[$key] = new OrderShipmentOptions(
            $this->objectManager,
            $magentoShipment->getOrder(),
            $options,
            $this->defaultOptions,
            $magentoShipment
        );
    }

    /**
     * @throws LocalizedException when the order's store has no API key
     * @throws \RuntimeException  when the order cannot be exported as stored
     */
    public function build(Track $magentoTrack, array $options, int $colloNumber = 1): BuiltShipment
    {
        $magentoShipment = $magentoTrack->getShipment();

        $order       = $magentoShipment->getOrder();
        $address     = $magentoShipment->getShippingAddress();
        $incrementId = (string) $order->getIncrementId();
        $apiKey      = $this->apiProvider->apiKeyForStore((int) $order->getStoreId());

        // the observer builds on save_before, when the shipment has no id yet
        $shipmentId      = $magentoShipment->getEntityId() ? (int) $magentoShipment->getEntityId() : null;
        $shipmentOptions = $this->shipmentOptionsFor($magentoShipment, $options);
        $deliveryOptions = $shipmentOptions->deliveryOptions();
        $packageType     = $shipmentOptions->packageType();
        $weight          = $this->weight->getShipmentWeightInGrams(
            $magentoTrack,
            $packageType,
            $this->getDigitalStampPreset($options, $shipmentOptions->carrierName())
        );

        $shipment = (new Shipment())
            ->setCarrier($shipmentOptions->carrierId())
            ->setReferenceIdentifier(self::referenceIdentifierFor((string) ($shipmentId ?? $incrementId), $colloNumber))
            ->setRecipient($this->recipient($address, $this->storedAccount->homeCountryForApiKey($apiKey)))
            ->setPhysicalProperties(self::physicalProperties($weight, $deliveryOptions))
            ->setOptions($shipmentOptions->shipmentOptions())
            ->setGeneralSettings((new GeneralSettings())->setSaveRecipientAddress(0));

        if ($deliveryOptions->isPickup()) {
            $shipment->setPickup($this->pickup($deliveryOptions));
        }

        if ($this->countryService->isRow((string) $address->getCountryId())) {
            $shipment->setCustomsDeclaration(
                $this->customsBuilder->build($magentoShipment, $weight, $incrementId)
            );
        }

        $this->assertValid($shipment);

        return new BuiltShipment($shipment, $magentoTrack, $apiKey, $incrementId);
    }

    /** The weight in grams, and the length, width and height in cm a merchant saved on the order. */
    private static function physicalProperties(int $weight, DeliveryOptions $deliveryOptions): array
    {
        return ['weight' => $weight] + $deliveryOptions->getDimensions();
    }

    /**
     * Get "<shipment entity id>-<collo number>", or "<order increment id>-<collo number>" for a shipment
     * that is not saved yet.
     *
     * A label_amount above one makes several tracks for one shipment, and create() pairs a response
     * by this value, so each track needs its own.
     */
    private static function referenceIdentifierFor(string $shipmentKey, int $colloNumber): string
    {
        return "$shipmentKey-$colloNumber";
    }

    private function recipient($address, string $localCountry): array
    {
        $street = SplitStreet::splitStreet(
            implode(' ', $address->getStreet() ?? []),
            $localCountry,
            (string) $address->getCountryId()
        );

        return array_filter([
            'cc'            => (string) $address->getCountryId(),
            'postal_code'   => $this->recipientFields->postalCode($address),
            'city'          => (string) $address->getCity(),
            'street'        => $street->getStreet(),
            'number'        => (string) $street->getNumber(),
            'number_suffix' => (string) $street->getNumberSuffix(),
            'box_number'    => (string) $street->getBoxNumber(),
            'person'        => $this->recipientFields->person($address),
            'company'       => (string) $address->getCompany(),
            'email'         => (string) $address->getEmail(),
            'phone'         => (string) $address->getTelephone(),
            'state'         => $this->recipientFields->state($address),
        ], static fn($value): bool => null !== $value && '' !== $value);
    }

    private function pickup(DeliveryOptions $deliveryOptions): RefShipmentPickup
    {
        $location = $deliveryOptions->getPickupLocation();

        if (null === $location) {
            throw new \RuntimeException((string) __('this order is a pickup but carries no pickup location'));
        }

        $pickup = (new RefShipmentPickup())
            ->setPostalCode($location->getPostalCode())
            ->setStreet($location->getStreet())
            ->setCity($location->getCity())
            ->setNumber($location->getNumber())
            ->setCc($location->getCountry())
            ->setLocationName($location->getLocationName())
            ->setLocationCode($location->getLocationCode());

        if ($location->getRetailNetworkId()) {
            $pickup->setRetailNetworkId($location->getRetailNetworkId());
        }

        return $pickup;
    }

    /**
     * Get the digital stamp weight posted with the export, else the configured default; 0 when neither
     * is set. Read for every package type; Weight uses it for a digital stamp only.
     */
    private function getDigitalStampPreset(array $options, string $carrierName): int
    {
        return (int) (($options['digital_stamp_weight'] ?? null) ?: $this->defaultOptions->getDigitalStampDefaultWeight($carrierName));
    }

    /** @throws \RuntimeException with the problems, so one bad shipment does not fail the batch */
    private function assertValid(Shipment $shipment): void
    {
        $problems = $this->validator->problemsWith($shipment);

        if ($problems) {
            throw new \RuntimeException(implode('; ', $problems));
        }
    }
}
