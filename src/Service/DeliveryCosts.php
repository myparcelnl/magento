<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;

/**
 * The shipping price of a quote: the conditions of the quote, priced by DeliveryCostsMatrix.
 */
class DeliveryCosts
{
    use NeedsQuoteProps;

    private Weight              $weight;
    private Config              $config;
    private Tax                 $tax;
    private OrderAmount         $orderAmount;
    private DeliveryCostsMatrix $matrix;
    private StoredAccount       $storedAccount;

    public function __construct(
        Weight              $weight,
        Config              $config,
        Tax                 $tax,
        OrderAmount         $orderAmount,
        DeliveryCostsMatrix $matrix,
        StoredAccount       $storedAccount
    ) {
        $this->weight        = $weight;
        $this->config        = $config;
        $this->tax           = $tax;
        $this->orderAmount   = $orderAmount;
        $this->matrix        = $matrix;
        $this->storedAccount = $storedAccount;
    }

    /**
     * Returns the base price with Magento tax settings applied, for displaying to the client.
     *
     * @param Quote       $quote to get the weight and default carrier, package type and country, and calculate tax
     * @param string|null $carrierName override carrier from quote if you want
     * @param string|null $packageTypeName override package type from quote if you want
     * @param string|null $countryCode override country from quote->shippingAddress if you want
     * @param string|null $deliveryTypeName the delivery type to price, standard when null
     * @param float|null  $orderAmount see getOrderAmount(), computed from the quote when null
     * @return float
     * @uses DeliveryCosts::getBasePrice()
     */
    public function getBasePriceForClient(Quote $quote, ?string $carrierName = null, ?string $packageTypeName = null, ?string $countryCode = null, ?string $deliveryTypeName = null, ?float $orderAmount = null): float
    {
        $price = $this->getBasePrice($quote, $carrierName, $packageTypeName, $countryCode, $deliveryTypeName, $orderAmount);

        return $this->tax->shippingPrice($price, $quote);
    }

    /**
     * Get the base price without tax settings applied. Magento applies them later.
     *
     * @param Quote       $quote to get the weight and default carrier, package type and country, and calculate tax
     * @param string|null $carrierName override carrier from quote if you want
     * @param string|null $packageTypeName override package type from quote if you want
     * @param string|null $countryCode override country from quote->shippingAddress if you want
     * @param string|null $deliveryTypeName the delivery type to price, standard when null
     * @param float|null  $orderAmount see getOrderAmount(), computed from the quote when null
     * @return float
     */
    public function getBasePrice(Quote $quote, ?string $carrierName = null, ?string $packageTypeName = null, ?string $countryCode = null, ?string $deliveryTypeName = null, ?float $orderAmount = null): float
    {
        if ($this->config->getGeneralConfig('matrix/use_free_shipping')
            && $this->isFreeShippingAvailable()
        ) {
            return 0.0;
        }
        $defaultOptions = new DefaultOptions($quote);

        $carrierName = $carrierName ?? $defaultOptions->getCarrierName();
        $packageType = PackageType::NAMES_IDS_MAP[$packageTypeName] ?? $defaultOptions->getPackageType();
        $countryCode = $countryCode
            ?? $quote->getShippingAddress()->getCountryId()
            ?? $this->storedAccount->fallbackCountryForStore((int) $quote->getStoreId());
        $weight      = $this->weight->getItemsParcelWeightInGrams($quote->getAllItems(), $packageType);

        return $this->matrix->getPrice(
            [
                'carrier_name'  => $carrierName,
                'package_type'  => $packageType,
                'country'       => $countryCode,
                'weight'        => $weight,
                'order_amount'  => $orderAmount ?? $this->getOrderAmount($quote),
                'delivery_type' => $deliveryTypeName ?? DeliveryType::DEFAULT_NAME,
            ]
        );
    }

    /** Get the subtotal after discount, including tax, which the order amount conditions compare, see OrderAmount. */
    public function getOrderAmount(Quote $quote): float
    {
        return $this->orderAmount->get($quote);
    }

    /**
     * Convert euros to cents. Rounded, not truncated: 0.29 * 100 is 28.999999999999996 in binary
     * floating point, and a cast makes 29 cents into 28.
     *
     * @param float $price in Euros
     *
     * @return int price in cents
     */
    public static function getPriceInCents(float $price): int
    {
        return self::roundHalfUp($price * 100);
    }

    /**
     * Round half up, the same on every PHP version. round() changed in PHP 8.4: 1.005 * 100 gives
     * 101 before 8.4 and 100 from 8.4.
     *
     * @TODO Use round() when the minimum PHP version is 8.4.
     */
    public static function roundHalfUp(float $value): int
    {
        return (int) floor($value + 0.5);
    }
}
