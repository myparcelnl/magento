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
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Model\Shipment\OptionSource;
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

    /** Whether requestCapabilities() asked already; its answer may be null. */
    private bool $requestAsked = false;

    private ?CapabilitySet $requestCapabilities = null;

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
     */
    private function getInsurance(): int
    {
        $configured = $this->options['insurance'] ?? $this->defaultOptions->getDefaultInsurance($this->carrier);

        return $this->clampInsurance((int) $configured);
    }

    /**
     * The only clamp: the posted, the configured and the required insurance amount all pass through it.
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
        $capabilities = $this->requestCapabilities();

        if (null === $capabilities) {
            return null;
        }

        return InsuranceRange::fromOptionValue(
            $capabilities->optionValue($this->carrier, (string) $this->packageType, ShipmentOption::INSURANCE)
        );
    }

    /**
     * What the account allows for this exact shipment, or null when that cannot be asked. Shared by
     * the insurance clamp and the dependency passes, so one resolve() asks once.
     */
    private function requestCapabilities(): ?CapabilitySet
    {
        if ($this->requestAsked) {
            return $this->requestCapabilities;
        }

        $this->requestAsked = true;

        // The exported type, not the stored one. An admin who switches a mailbox order to a package
        // would otherwise be clamped to the mailbox contract and ship under-insured. Both are needed
        // to ask a question narrow enough to trust: without the package type the answer is a union
        // across package types, and a union bound is not this shipment's bound.
        if (null === $this->cc || null === $this->packageType) {
            return null;
        }

        try {
            $this->requestCapabilities = $this->objectManager->get(CapabilitiesLookup::class)->forRequest(
                (int) $this->order->getStoreId(),
                $this->cc,
                $this->packageType,
                $this->carrier
            );
        } catch (Throwable $exception) {
            Logger::notice('Could not resolve the capabilities for this shipment', LogContext::of($exception));
        }

        return $this->requestCapabilities;
    }

    /** Standard delivery only: no country or carrier gate, that is a capabilities fact. */
    private function hasReceiptCode(): bool
    {
        if (! ShipmentOption::allowedForDeliveryType(
            ShipmentOption::RECEIPT_CODE,
            $this->deliveryOptions->getDeliveryType()
        )) {
            return false;
        }

        return $this->optionIsEnabled(ShipmentOption::RECEIPT_CODE);
    }

    private function hasSameDayDelivery(): bool
    {
        return $this->optionIsEnabled(ShipmentOption::SAME_DAY_DELIVERY);
    }

    /** Check whether a product attribute can force this option; ask it before reading any items. */
    public static function canProductsForce(string $option): bool
    {
        return in_array($option, ShipmentOption::FORCED_OPTIONS, true);
    }

    /**
     * Get what the products say about a forced option, or null when they say nothing. The export
     * (DefaultOptions) and the checkout (CartShippingRules) both ask this before the carrier default.
     *
     * Null is "no opinion", so the carrier default decides; an order without items must answer null.
     * An explicit non-'1' value is an opinion, and beats the carrier default.
     *
     * @param array $products quote or order items
     */
    public static function getOptionFromProducts(array $products, ProductAttributes $attributes, string $option): ?bool
    {
        if (! self::canProductsForce($option)) {
            return null;
        }

        // A product with no value is absent from the map: no opinion.
        $values = $attributes->getColumnForItems($products, $option);

        if (in_array('1', $values, true)) {
            return true;
        }

        return $values ? false : null;
    }

    /**
     * Check whether a carrier's default option is on for an order of this amount. The export and the
     * checkout both ask this.
     *
     * @param array<string,mixed> $defaultOptions the carrier's `default_options` group as stored;
     *                                            an empty `<option>_from_price` is 0
     */
    public static function isDefaultOptionOn(array $defaultOptions, string $option, float $orderAmount): bool
    {
        // Compare with '1' as a string: config.php can store int 1, large_format_active can store 'price'.
        return '1' === (string) ($defaultOptions["{$option}_active"] ?? '')
            && (float) ($defaultOptions["{$option}_from_price"] ?? 0) <= $orderAmount;
    }

    private function getLabelDescription(): string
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

    /**
     * Which OptionSource tier decided an option that is on. The sibling of optionIsEnabled(), read
     * only to settle an excludes conflict.
     */
    private function getDecidingSource(string $option): int
    {
        if (ShipmentOption::isAmount($option)) {
            return isset($this->options[$option]) ? OptionSource::POSTED : OptionSource::CONFIGURATION;
        }

        if (isset($this->options[$option])) {
            // The form posts each pre-checked default too, so a product option keeps its tier.
            return min(OptionSource::POSTED, $this->defaultOptions->getSourceOf($option, $this->carrier) ?? OptionSource::POSTED);
        }

        return $this->defaultOptions->getSourceOf($option, $this->carrier) ?? OptionSource::CONFIGURATION;
    }

    /**
     * Every option here is non-null.
     *
     * With the account's capabilities for this shipment, an option they offer and the module has no
     * rule for is decided like any other, an option they do not offer is left off, then excludes and
     * requires are applied. Without them, the options stay as chosen and the API decides.
     */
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

        $capabilities = $this->requestCapabilities();

        if (null === $capabilities || $capabilities->isPermissive()) {
            return ShipmentOptions::resolved($values);
        }

        $offered = $capabilities->optionsFor($this->carrier, $this->packageType);

        foreach ($offered as $option) {
            if (! array_key_exists($option, $values)) {
                $values[$option] = $this->optionIsEnabled($option);
            }
        }

        $values = $this->dropNotOffered($offered, $values);

        // Excludes first: an option that loses must not leave a companion behind.
        $values = $this->dropExcluded($capabilities, $values);

        return ShipmentOptions::resolved($this->addRequired($capabilities, $values));
    }

    /**
     * Switches off each option the carrier does not offer for this shipment, whatever switched it
     * on, as the PDK does: the API refuses the whole shipment otherwise.
     *
     * @param string[] $offered
     */
    private function dropNotOffered(array $offered, array $values): array
    {
        $options = ShipmentOptions::optionKeys();

        foreach (array_keys($this->getOptionsOn($values)) as $option) {
            if (! in_array($option, $options, true) || in_array($option, $offered, true)) {
                continue;
            }

            $values[$option] = ShipmentOption::isAmount($option) ? 0 : false;

            Logger::notice(sprintf(
                'Shipment option %s left off order %s: %s does not offer it for this shipment.',
                $option,
                $this->order->getIncrementId(),
                $this->carrier
            ));
        }

        return $values;
    }

    /**
     * Switches off each option that conflicts with one from a stronger source. Options are visited
     * strongest source first, so an option only ever loses to one that stays.
     */
    private function dropExcluded(CapabilitySet $capabilities, array $values): array
    {
        $ranked = [];

        foreach (array_keys($this->getOptionsOn($values)) as $position => $option) {
            $ranked[] = [$this->getDecidingSource($option), $position, $option];
        }

        // The position breaks ties, because usort() is not stable before PHP 8.
        // @TODO INT-2124: drop the position when PHP 8 is the minimum.
        usort($ranked, static function (array $left, array $right): int {
            return [$left[0], $left[1]] <=> [$right[0], $right[1]];
        });

        $kept = [];

        foreach ($ranked as [$tier, , $option]) {
            foreach ($kept as $winner => $winnerTier) {
                if ($winnerTier < $tier && $this->excludes($capabilities, $option, $winner)) {
                    $values[$option] = ShipmentOption::isAmount($option) ? 0 : false;

                    Logger::notice(sprintf(
                        'Shipment option %s left off order %s: it excludes %s, which came from a stronger source.',
                        $option,
                        $this->order->getIncrementId(),
                        $winner
                    ));

                    continue 2;
                }
            }

            $kept[$option] = $tier;
        }

        return $values;
    }

    /**
     * Switches on each companion an option requires. One level only, and never a companion that an
     * option already on excludes: PostNL insurance requires signature, which receipt code excludes.
     */
    private function addRequired(CapabilitySet $capabilities, array $values): array
    {
        $optionsOn = array_keys($this->getOptionsOn($values));

        foreach ($optionsOn as $option) {
            foreach ($capabilities->requiresFor($this->carrier, $this->packageType, $option) as $companion) {
                if ($this->isOn($values, $companion)
                    || $this->isExcludedByAny($capabilities, $companion, array_keys($this->getOptionsOn($values)))
                ) {
                    continue;
                }

                if (ShipmentOption::INSURANCE === $companion) {
                    $amount = $this->getRequiredInsuranceAmount();

                    if (0 === $amount) {
                        Logger::notice(sprintf(
                            'Order %s: %s requires insurance, but no insurance amount is configured and the contract sets no minimum.',
                            $this->order->getIncrementId(),
                            $option
                        ));

                        continue;
                    }

                    $values[$companion] = $amount;
                } else {
                    $values[$companion] = true;
                }

                // The customer may not have been offered this option, and did not pay for it.
                Logger::notice(sprintf(
                    'Shipment option %s added to order %s, because %s requires it.',
                    $companion,
                    $this->order->getIncrementId(),
                    $option
                ));
            }
        }

        return $values;
    }

    /** The configured amount without the from-price, then the contract minimum, clamped. */
    private function getRequiredInsuranceAmount(): int
    {
        $amount = $this->defaultOptions->getRequiredInsurance($this->carrier);

        if (0 === $amount) {
            $range  = $this->insuranceRange();
            $amount = null === $range ? 0 : $range->min();
        }

        return $this->clampInsurance($amount);
    }

    /** @return array<string,mixed> the entries of $values that are shipment options and on */
    private function getOptionsOn(array $values): array
    {
        unset($values[ShipmentOptions::LABEL_DESCRIPTION]);

        return array_filter($values, function (string $option) use ($values): bool {
            return $this->isOn($values, $option);
        }, ARRAY_FILTER_USE_KEY);
    }

    private function isOn(array $values, string $option): bool
    {
        if (ShipmentOption::isAmount($option)) {
            return 0 < (int) ($values[$option] ?? 0);
        }

        return (bool) ($values[$option] ?? false);
    }

    /** Either side may list the exclusion: the API does not promise to list it on both. */
    private function excludes(CapabilitySet $capabilities, string $option, string $other): bool
    {
        return in_array($other, $capabilities->excludesFor($this->carrier, $this->packageType, $option), true)
               || in_array($option, $capabilities->excludesFor($this->carrier, $this->packageType, $other), true);
    }

    /** @param string[] $options */
    private function isExcludedByAny(CapabilitySet $capabilities, string $option, array $options): bool
    {
        foreach ($options as $other) {
            if ($this->excludes($capabilities, $option, $other)) {
                return true;
            }
        }

        return false;
    }
}
