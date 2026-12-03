<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use Throwable;

/**
 * Decides what shipment options one shipment gets, from the posted options, the configured
 * defaults, the country, the carrier and per-product attributes. Answers with a ShipmentOptions.
 *
 * Takes the parsed DeliveryOptions, never the order column: one parse keeps every reader in step.
 */
class ShipmentOptionsResolver
{
    /**
     * The checkboxes with a rule of their own; every other toggle in ShipmentOption::DEFINITIONS is
     * taken as chosen. Add an entry only when an option needs one.
     */
    private const RULES = [
        ShipmentOption::RECEIPT_CODE => 'hasReceiptCode',
    ];

    private const ORDER_NUMBER      = '%order_nr%';
    private const DELIVERY_DATE     = '%delivery_date%';
    private const PRODUCT_ID        = '%product_id%';
    private const PRODUCT_NAME      = '%product_name%';
    private const PRODUCT_QTY       = '%product_qty%';

    private string $carrier;

    private DefaultOptions $defaultOptions;

    private ObjectManagerInterface $objectManager;

    private array $options;

    private Config $config;

    private Order $order;

    private DeliveryOptions $deliveryOptions;

    private ?string $cc;

    /** Null on the PPS path: a fulfilment order has no Magento shipment. */
    private ?Shipment $shipment;

    /**
     * The type the shipment will actually carry, which is not always the one the checkout stored:
     * the admin form may have changed it. Null narrows nothing, so no capability bound applies.
     */
    private ?string $packageType;

    /** @var array|null the label's product row, read at most once per resolver */
    private ?array $labelProductRows = null;

    public function __construct(
        DefaultOptions         $defaultOptions,
        Order                  $order,
        DeliveryOptions        $deliveryOptions,
        ObjectManagerInterface $objectManager,
        string                 $carrier,
        array                  $options = [],
        ?Shipment              $shipment = null,
        ?string                $packageType = null
    )
    {
        $this->defaultOptions  = $defaultOptions;
        $this->deliveryOptions = $deliveryOptions;
        $this->config         = $objectManager->get(Config::class);
        $this->order          = $order;
        $this->objectManager  = $objectManager;
        $this->carrier        = $carrier;
        $this->options        = $options;
        $this->cc             = $order->getShippingAddress() ? $order->getShippingAddress()->getCountryId() : null;
        $this->shipment       = $shipment;
        $this->packageType    = $packageType;
    }

    /**
     * The insured amount for this shipment, in whole euros, bounded by what the account's contract
     * allows for this destination and package type.
     *
     * This is the **only** clamp. Both inputs pass through it: an amount posted from the
     * admin New Shipment form and the amount the merchant's configuration resolves to.
     */
    public function getInsurance(): int
    {
        $configured = $this->options['insurance'] ?? $this->defaultOptions->getDefaultInsurance($this->carrier);

        return $this->clampInsurance((int) $configured);
    }

    /**
     * Falls open: bounds we cannot resolve leave the amount alone and let the API decide, rather than
     * shipping a parcel less insured than the merchant asked for.
     */
    private function clampInsurance(int $amount): int
    {
        $range = $this->insuranceRange();

        if (null === $range) {
            return $amount;
        }

        // Zero means the option is left out of the request, so it survives a contract minimum above
        // zero: the minimum bounds an insured parcel, not whether a parcel is insured. Only a
        // contract that requires insurance overrides it.
        if (0 === $amount) {
            if (! $range->isRequired()) {
                return 0;
            }

            Logger::notice(sprintf(
                'Insurance for order %s raised to %d, the minimum %s requires.',
                $this->order->getIncrementId(),
                $range->min(),
                $this->carrier
            ));

            return $range->min();
        }

        if ($range->contains($amount)) {
            return $amount;
        }

        $clamped = $range->clamp($amount);

        Logger::notice(sprintf(
            'Insurance for order %s clamped from %d to %d, the contract range for %s being %d-%d.',
            $this->order->getIncrementId(),
            $amount,
            $clamped,
            $this->carrier,
            $range->min(),
            $range->max()
        ));

        return $clamped;
    }

    private function insuranceRange(): ?InsuranceRange
    {
        // The exported type, not the stored one. An admin who switches a mailbox order to a package
        // would otherwise be clamped to the mailbox contract and ship under-insured.
        $packageType = $this->packageType;

        // Both are needed to ask a question narrow enough to trust: without the package type the
        // answer is a union across package types, and a union bound is not this shipment's bound.
        if (null === $this->cc || null === $packageType) {
            return null;
        }

        try {
            $capabilities = $this->objectManager->get(CapabilitiesLookup::class)->forRequest(
                (int) $this->order->getStoreId(),
                $this->cc,
                $packageType,
                $this->carrier
            );
        } catch (Throwable $e) {
            Logger::notice('Could not resolve the insurance range', LogContext::of($e));

            return null;
        }

        return InsuranceRange::fromOptionValue(
            $capabilities->optionValue($this->carrier, $packageType, ShipmentOption::INSURANCE)
        );
    }

    /** Standard delivery only: no country or carrier gate, that is a capabilities fact. */
    public function hasReceiptCode(): bool
    {
        if (! ShipmentOption::allowedForDeliveryType(
            ShipmentOption::RECEIPT_CODE,
            $this->deliveryOptions->getDeliveryType()
        )) {
            return false;
        }

        return $this->optionIsEnabled(ShipmentOption::RECEIPT_CODE);
    }

    public function hasSameDayDelivery(): bool
    {
        return $this->optionIsEnabled(ShipmentOption::SAME_DAY_DELIVERY);
    }

    /**
     * Get what the products say about a forced option, or null when they say nothing. The export
     * (DefaultOptions) and the checkout (CartShippingRules) both ask this before the carrier default.
     *
     * Null is "no opinion", so the carrier default decides; an order without items must answer null.
     * An explicit non-'1' value is an opinion, and beats the carrier default.
     *
     * @param iterable $products quote or order items
     */
    public static function getOptionFromProducts($products, ProductAttributes $attributes, string $option): ?bool
    {
        if (! in_array($option, ShipmentOption::FORCED_OPTIONS, true)) {
            return null;
        }

        $productIds = [];

        foreach ($products as $product) {
            $productIds[] = (int) $product['product_id'];
        }

        $values    = $attributes->getColumn($productIds, $option);
        $hasOption = null;

        foreach ($productIds as $productId) {
            $value = $values[$productId] ?? null;

            if ('1' === $value) {
                return true;
            }

            // A product with no value is absent from the map: no opinion.
            if (null !== $value) {
                $hasOption = false;
            }
        }

        return $hasOption;
    }

    /**
     * Check whether a carrier's default option is on for an order of this amount. The export and the
     * checkout both ask this.
     *
     * @param mixed $active    the `<option>_active` setting
     * @param mixed $fromPrice the `<option>_from_price` setting; empty is 0
     */
    public static function isDefaultOptionOn($active, $fromPrice, float $orderAmount): bool
    {
        // Compare with '1': large_format_active can store 'price', which casts to true.
        return '1' === (string) $active && (float) $fromPrice <= $orderAmount;
    }

    public function getLabelDescription(): string
    {
        $labelDescription = $this->config->getGeneralConfig(
            'print/label_description',
            (int) $this->order->getStoreId()
        );

        if (! $labelDescription) {
            return '';
        }

        $checkoutDate     = $this->deliveryOptions->getDate();
        $productInfo      = self::namesAProduct($labelDescription) ? $this->labelProductRows() : [];
        $labelDescription = str_replace(
            [
                self::ORDER_NUMBER,
                self::DELIVERY_DATE,
                self::PRODUCT_ID,
                self::PRODUCT_NAME,
                self::PRODUCT_QTY,
            ],
            [
                $this->order->getIncrementId(),
                Dating::convertDeliveryDate($checkoutDate, 'd-m-Y') ?: '',
                $this->getProductInfo($productInfo, 'product_id'),
                $this->getProductInfo($productInfo, 'name'),
                $productInfo ? round((float) $this->getProductInfo($productInfo, 'qty')) : null,
            ],
            $labelDescription
        );

        return (string) $labelDescription;
    }

    /**
     * @param array  $productInfo
     * @param string $field
     *
     * @return string|null
     */
    private function getProductInfo(array $productInfo, string $field): ?string
    {
        if ($productInfo) {
            return null === $productInfo[0][$field] ? null : (string) $productInfo[0][$field];
        }

        return null;
    }

    /** Whether the template asks for a product at all, so a label that names none costs no query. */
    private static function namesAProduct(string $labelDescription): bool
    {
        foreach ([self::PRODUCT_ID, self::PRODUCT_NAME, self::PRODUCT_QTY] as $placeholder) {
            if (false !== strpos($labelDescription, $placeholder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The row %product_id%, %product_name% and %product_qty% read from: the shipment's first item,
     * from memory because the New Shipment form builds the label before the shipment is saved. The
     * PPS path has no shipment and reads the order's first item.
     */
    private function labelProductRows(): array
    {
        if (null !== $this->labelProductRows) {
            return $this->labelProductRows;
        }

        if (null !== $this->shipment) {
            $item = $this->shipment->getAllItems()[0] ?? null;

            return $this->labelProductRows = null === $item ? [] : [[
                'product_id' => $item->getProductId(),
                'name'       => $item->getName(),
                'qty'        => $item->getQty(),
            ]];
        }

        /** @var ResourceConnection $connection */
        $connection = $this->objectManager->get(ResourceConnection::class);
        $conn       = $connection->getConnection();
        $select     = $conn->select()
            ->from(['main_table' => $connection->getTableName('sales_order_item')], ['product_id', 'name'])
            ->columns(['qty' => 'main_table.qty_ordered'])
            ->where('main_table.order_id=?', (int) $this->order->getId())
            ->order('main_table.item_id ASC')
            ->limit(1);

        return $this->labelProductRows = $conn->fetchAll($select);
    }

    /** The option as chosen, or else what DefaultOptions::hasOptionSet() says. */
    private function optionIsEnabled(string $optionKey): bool
    {
        return (bool) ($this->options[$optionKey] ??
                       $this->defaultOptions->hasOptionSet($optionKey, $this->carrier));
    }

    /** Every option here is non-null. */
    public function resolve(): ShipmentOptions
    {
        $values = [
            ShipmentOption::INSURANCE          => $this->getInsurance(),
            ShipmentOptions::LABEL_DESCRIPTION => $this->getLabelDescription(),
            ShipmentOption::SAME_DAY_DELIVERY  => $this->hasSameDayDelivery(),
        ];

        foreach (ShipmentOption::having('toggle') as $option) {
            $values[$option] = isset(self::RULES[$option])
                ? $this->{self::RULES[$option]}()
                : $this->optionIsEnabled($option);
        }

        return ShipmentOptions::of($values);
    }
}
