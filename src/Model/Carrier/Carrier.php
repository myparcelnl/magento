<?php

declare(strict_types=1);

/**
 * Set MyParcel Shipping methods
 *
 * LICENSE: This source file is subject to the Creative Commons License.
 * It is available through the world-wide-web at this URL:
 * http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US
 *
 * If you want to add improvements, please create a fork in our GitHub:
 * https://github.com/myparcelnl
 *
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release 0.1.0
 */

namespace MyParcelNL\Magento\Model\Carrier;

use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\ResultFactory;
use MyParcelNL\Magento\Model\Source\PricedDeliveryType;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\NeedsQuoteProps;
use MyParcelNL\Magento\Service\Tax;
use MyParcelNL\Sdk\Adapter\DeliveryOptions\ShipmentOptionsV3Adapter;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLEuroplus;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLForYou;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLParcelConnect;
use MyParcelNL\Sdk\Model\Carrier\CarrierDPD;
use MyParcelNL\Sdk\Model\Carrier\CarrierFactory;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Model\Carrier\CarrierTrunkrs;
use MyParcelNL\Sdk\Model\Carrier\CarrierUPSStandard;
use MyParcelNL\Sdk\Model\Consignment\AbstractConsignment;
use Psr\Log\LoggerInterface;

class Carrier extends AbstractCarrier implements CarrierInterface
{
    use NeedsQuoteProps;

    public const CODE = 'myparcel'; // same as in /etc/config.xml and the carrier group in system.xml

    protected $_code = self::CODE; // $_code is a mandatory property for a Magento carrier
    protected $_name;
    protected $_title;

    private Tax           $tax;
    private Config        $config;
    private DeliveryCosts $deliveryCosts;
    private ResultFactory $rateResultFactory;
    private MethodFactory $rateMethodFactory;

    public const ALLOWED_CARRIER_CLASSES = [
        CarrierPostNL::class,
        CarrierDHLForYou::class,
        CarrierDHLEuroplus::class,
        CarrierDHLParcelConnect::class,
        CarrierUPSStandard::class,
        CarrierDPD::class,
        CarrierTrunkrs::class,
    ];

    private const PACKAGE_TYPE_TITLES = [
        AbstractConsignment::PACKAGE_TYPE_PACKAGE_NAME       => 'Package',
        AbstractConsignment::PACKAGE_TYPE_MAILBOX_NAME       => 'Mailbox',
        AbstractConsignment::PACKAGE_TYPE_DIGITAL_STAMP_NAME => 'Digital stamp',
        AbstractConsignment::PACKAGE_TYPE_PACKAGE_SMALL_NAME => 'Packet',
    ];

    private const SHIPMENT_OPTION_TITLES = [
        AbstractConsignment::SHIPMENT_OPTION_SIGNATURE         => 'Signature',
        AbstractConsignment::SHIPMENT_OPTION_ONLY_RECIPIENT    => 'Only recipient',
        AbstractConsignment::SHIPMENT_OPTION_HIDE_SENDER       => 'Hide sender',
        AbstractConsignment::SHIPMENT_OPTION_PRIORITY_DELIVERY => 'Priority delivery',
        AbstractConsignment::SHIPMENT_OPTION_RECEIPT_CODE      => 'Receipt code',
        AbstractConsignment::SHIPMENT_OPTION_SAME_DAY_DELIVERY => 'Same day delivery',
    ];

    private const DELIVERY_TYPE_TITLE_KEYS = [
        AbstractConsignment::DELIVERY_TYPE_STANDARD_NAME => 'standard_delivery_title',
        AbstractConsignment::DELIVERY_TYPE_MORNING_NAME  => 'morning_title',
        AbstractConsignment::DELIVERY_TYPE_EVENING_NAME  => 'evening_title',
        AbstractConsignment::DELIVERY_TYPE_PICKUP_NAME   => 'pickup_title',
    ];

    private const SHIPMENT_OPTION_TITLE_KEYS = [
        AbstractConsignment::SHIPMENT_OPTION_SIGNATURE         => 'signature_title',
        AbstractConsignment::SHIPMENT_OPTION_ONLY_RECIPIENT    => 'only_recipient_title',
        AbstractConsignment::SHIPMENT_OPTION_HIDE_SENDER       => 'hide_sender_title',
        AbstractConsignment::SHIPMENT_OPTION_PRIORITY_DELIVERY => 'priority_delivery_title',
        AbstractConsignment::SHIPMENT_OPTION_RECEIPT_CODE      => 'receipt_code_title',
        AbstractConsignment::SHIPMENT_OPTION_SAME_DAY_DELIVERY => 'same_day_title',
    ];

    private const PACKAGE_TYPE_TITLE_KEYS = [
        AbstractConsignment::PACKAGE_TYPE_MAILBOX_NAME       => 'mailbox_title',
        AbstractConsignment::PACKAGE_TYPE_DIGITAL_STAMP_NAME => 'digital_stamp_title',
        AbstractConsignment::PACKAGE_TYPE_PACKAGE_SMALL_NAME => 'package_small_title',
    ];

    /**
     * Carrier constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param ErrorFactory         $rateErrorFactory
     * @param LoggerInterface      $logger
     * @param Tax                  $tax
     * @param Config               $config
     * @param DeliveryCosts        $deliveryCosts
     * @param ResultFactory        $rateFactory
     * @param MethodFactory        $rateMethodFactory
     * @param array                $data
     *
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ErrorFactory         $rateErrorFactory,
        LoggerInterface      $logger,
        Tax                  $tax,
        Config               $config,
        DeliveryCosts        $deliveryCosts,
        ResultFactory        $rateFactory,
        MethodFactory        $rateMethodFactory,
        array                $data = []
    )
    {
        parent::__construct(
            $scopeConfig,
            $rateErrorFactory,
            $logger,
            $data,
        );

        $this->_name  = $config->getMagentoCarrierConfig('name') ?: self::CODE;
        $this->_title = $config->getMagentoCarrierConfig('title') ?: self::CODE;

        $this->tax               = $tax;
        $this->config            = $config;
        $this->rateResultFactory = $rateFactory;
        $this->rateMethodFactory = $rateMethodFactory;
        $this->deliveryCosts     = $deliveryCosts;
    }

    public function collectRates(RateRequest $request)
    {
        if (! $this->getConfigFlag('active')) {
            return false;
        }

        $quote = $this->getQuoteFromRateRequest($request);

        if (null === $quote) {
            throw new InvalidArgumentException('No quote found in request');
        }

        $result = $this->rateResultFactory->create();
        $method = $this->rateMethodFactory->create();

        $method->setCarrier($this->_code);
        $method->setCarrierTitle($this->_title);
        $method->setMethod($this->_code);
        $method->setMethodTitle($this->getMethodTitle($quote));
        $method->setPrice((string) $this->getMethodAmount($quote));

        $result->append($method);

        return $result;
    }

    public function getMethodForFrontend(Quote $quote): array
    {
        $amount = $this->getMethodAmount($quote);

        return [
            'amount'         => $amount,
            'available'      => true,
            'base_amount'    => $amount,
            'carrier_code'   => $this->_code,
            'carrier_title'  => $this->_title,
            'error_message'  => '',
            'method_code'    => $this->_code,
            'method_title'   => $this->getMethodTitle($quote),
            'price_excl_tax' => $this->tax->excludingVat($amount, $quote),
            'price_incl_tax' => $this->tax->includingVat($amount, $quote),
        ];
    }

    private function getMethodAmount(Quote $quote): float
    {
        $deliveryOptions = $this->getDeliveryOptionsFromQuote($quote);
        $configPath      = Config::CARRIERS_XML_PATH_MAP[$deliveryOptions->getCarrier()] ?? '';
        $shipmentOptions = $deliveryOptions->getShipmentOptions() ?? new ShipmentOptionsV3Adapter([]);
        $deliveryType    = $deliveryOptions->getDeliveryType();
        $shipmentFees    = [
            'delivery/only_recipient_fee'   => $shipmentOptions->hasOnlyRecipient(),
            'delivery/signature_fee'        => $shipmentOptions->hasSignature(),
            'delivery/receipt_code_fee'     => $shipmentOptions->hasReceiptCode(),
            'mailbox/priority_delivery_fee' => $shipmentOptions->isPriorityDelivery(),
        ];

        // the nulls take carrier, package type and country from the quote
        $amount = $this->deliveryCosts->getBasePrice($quote, null, null, null, $deliveryType);
        // the delivery type is never below 0 before the option fees, as Checkout::deliveryTypePrice() shows it
        $amount = max(0.0, $amount + (float) $this->config->getConfigValue("$configPath$deliveryType/fee"));

        foreach ($shipmentFees as $key => $value) {
            if (! $value) {
                continue;
            }
            $amount += (float) $this->config->getConfigValue("$configPath$key");
        }

        // the method should never give a discount on the order, so we return 0 if the amount is negative
        return max(0, $amount);
    }

    private function getMethodTitle(Quote $quote): string
    {
        $deliveryOptions = $this->getDeliveryOptionsFromQuote($quote);
        $shipmentOptions = $deliveryOptions->getShipmentOptions() ?? new ShipmentOptionsV3Adapter([]);
        $carrierName     = $deliveryOptions->getCarrier();
        $storeId         = (int) $quote->getStoreId();

        if (null === $carrierName || '0' === $this->config->getGeneralConfig('shipping_methods/show_details_in_summary', $storeId)) {
            return $this->config->getMagentoCarrierConfig('name');
        }

        try {
            $carrierHuman = CarrierFactory::createFromName($carrierName)->getHuman();
        } catch (\Throwable $e) {
            $carrierHuman = $carrierName;
        }

        $deliveryType      = (string) $deliveryOptions->getDeliveryType();
        $deliveryTypeTitle = PricedDeliveryType::TITLES[$deliveryType] ?? $deliveryType;
        $deliveryTypeTitle = $this->getConfiguredTitle(self::DELIVERY_TYPE_TITLE_KEYS[$deliveryType] ?? null, $deliveryTypeTitle, $storeId);
        $packageType       = (string) $deliveryOptions->getPackageType();
        $packageTypeTitle  = $this->getConfiguredTitle(
            self::PACKAGE_TYPE_TITLE_KEYS[$packageType] ?? null,
            self::PACKAGE_TYPE_TITLES[$packageType] ?? $packageType,
            $storeId
        );

        ob_start();
        echo $carrierHuman, ' ', $deliveryTypeTitle, ', ', $packageTypeTitle;

        foreach ($shipmentOptions->toArray() as $key => $value) {
            if ($value && isset(self::SHIPMENT_OPTION_TITLES[$key])) {
                echo ', ', $this->getConfiguredTitle(self::SHIPMENT_OPTION_TITLE_KEYS[$key] ?? null, self::SHIPMENT_OPTION_TITLES[$key], $storeId);
            }
        }

        return trim(ob_get_clean());
    }

    private function getConfiguredTitle(?string $key, string $fallback, int $storeId): string
    {
        $title = null === $key ? null : $this->config->getGeneralConfig("delivery_titles/$key", $storeId);

        return (string) ($title ?: __($fallback));
    }

    public function processAdditionalValidation(DataObject $request): bool
    {
        return true;
    }

    /**
     * Get allowed shipping methods
     *
     * @return array
     */
    public function getAllowedMethods(): array
    {
        return [$this->_code => $this->_name];
    }

    public function isTrackingAvailable(): bool
    {
        // TODO: Implement isTrackingAvailable() method.
        return true;
    }
}
