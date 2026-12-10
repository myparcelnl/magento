<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * Prices a set of quote conditions with the merchant's delivery costs matrix. The rule with the most
 * points wins; without a rule, the shipping cost of the Magento carrier applies.
 */
class DeliveryCostsMatrix
{
    private Config $config;

    /** The checkout prices every delivery type of every carrier, so decode the matrix once. */
    private array $decodedMatrixCache = [];

    /**
     * The points will be added to the total points for each condition that is met.
     * The price associated with the condition with the most points will be used.
     * Distribute points in a way that the most specific condition has the most points, and less specific conditions
     * cannot override more specific conditions.
     *
     * The country conditions outrank all others together, so the price of a country changes only through a rule for
     * that country. Every condition a rule names must be met, or the rule is ruled out. A rule without conditions is
     * the merchant's default, and without any rule left the carrier's shipping cost applies.
     */
    private const CONDITIONS = [
        'country'              => 256,
        'country_part_of'      => 128,
        'delivery_type'        => 64,
        'minimum_order_amount' => 32,
        'maximum_order_amount' => 16,
        'package_type'         => 8,
        'carrier_name'         => 4,
        'maximum_weight'       => 2,
        'unspecified'          => 1, // when a condition is not specified, it should be considered met, but least specific
    ];

    /** The quote values every getPrice() call must supply. */
    private const REQUIRED_CONDITIONS = ['carrier_name', 'package_type', 'country', 'weight', 'order_amount', 'delivery_type'];

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Get the price for the conditions, using self::CONDITIONS to determine the hierarchy.
     * If no conditions are met, the default shipping cost from the Magento carrier settings will be used.
     *
     * @param array $conditions the quote values of self::REQUIRED_CONDITIONS
     */
    public function getPrice(array $conditions): float
    {
        foreach (self::REQUIRED_CONDITIONS as $required) {
            if (! isset($conditions[$required])) {
                throw new \InvalidArgumentException('Missing required conditions');
            }
        }

        // a type outside DeliveryType::pricedPerTypeNames() is a fee on top of standard delivery
        if (! in_array($conditions['delivery_type'], DeliveryType::pricedPerTypeNames(), true)) {
            $conditions['delivery_type'] = DeliveryType::DEFAULT_NAME;
        }

        $json = $this->config->getGeneralConfig('matrix/delivery_costs');
        if (null === $json) {
            return (float) $this->config->getMagentoCarrierConfig('shipping_cost');
        }

        $matrix = $this->decodedMatrixCache[$json] ??= (json_decode($json, true, 8) ?? []);
        $return = [];

        foreach ($matrix as $definition) {
            if (! isset($definition['conditions']) || ! is_array(($definedConditions = $definition['conditions']))) {
                continue;
            }

            $totalPoints = $this->scoreDefinition($conditions, $definedConditions);

            if (null === $totalPoints) {
                continue;
            }

            // the tightest thresholds of this definition, all met, for the tie-break in the sort below
            $minimum = -INF;
            $maximum = INF;
            foreach ($definedConditions as $definedCondition) {
                $value = (float) ($definedCondition['value'] ?? 0);
                if ('minimum_order_amount' === ($definedCondition['type'] ?? '')) {
                    $minimum = max($minimum, $value);
                }
                if ('maximum_order_amount' === ($definedCondition['type'] ?? '')) {
                    $maximum = min($maximum, $value);
                }
            }

            $return[] = [
                'definition' => $definition,
                // the sort rank: points first, between equal points the tightest met threshold wins, the
                // highest minimum, then the lowest maximum (negated, so every key ranks higher-is-better)
                'rank'       => [$totalPoints, $minimum, -$maximum],
            ];
        }

        if (0 === count($return)) {
            // when nothing matched, act as a flat rate using the provided shipping cost
            return (float) $this->config->getMagentoCarrierConfig('shipping_cost');
        }

        // sort the highest rank first, then return the price from the first result, so tiered
        // thresholds price by the tier the merchant meant, whatever the order of the rules
        usort($return, static function (array $left, array $right) {
            return $right['rank'] <=> $left['rank'];
        });

        return (float) $return[0]['definition']['price'];
    }

    /**
     * Adds the points of every condition of a definition, see self::CONDITIONS.
     *
     * @param array $conditions actual conditions from the quote
     * @param array $definedConditions from the matrix
     * @return int|null null when a condition of the definition is not met
     */
    private function scoreDefinition(array $conditions, array $definedConditions): ?int
    {
        $totalPoints = 0;
        foreach (array_keys(self::CONDITIONS) as $condition) {
            if ('unspecified' === $condition) {
                continue;
            }

            $score = $this->scoreCondition($condition, $conditions, $definedConditions);

            if (0 === $score) {
                return null;
            }

            $totalPoints += $score;
        }

        return $totalPoints;
    }

    /**
     * Score one condition of the quote against the defined conditions in the matrix.
     * Several conditions of one type match when one of them matches, except the order amounts: a rule must meet each.
     *
     * @param string $condition the name of the condition from self::CONDITIONS
     * @param array  $conditions actual conditions from the quote
     * @param array  $definedConditions from the matrix, each an array with 'type' and 'value' keys
     * @return int 0 when not met, or the points for the condition when met, or 1 when unspecified.
     */
    private function scoreCondition(string $condition, array $conditions, array $definedConditions): int
    {
        $conditionIsChecked = false;

        foreach ($definedConditions as $definedCondition) {
            $type = $definedCondition['type'] ?? '';

            if ($type !== $condition) {
                continue;
            }

            $conditionIsChecked = true;
            $value              = $definedCondition['value'] ?? '';

            switch ($condition) {
                // an empty or non-numeric threshold is an unfinished rule, never met, instead of (float) '' matching every order
                case 'minimum_order_amount':
                    if (! is_numeric($value) || (float) $conditions['order_amount'] < (float) $value) {
                        return 0;
                    }
                    break;
                case 'maximum_order_amount':
                    if (! is_numeric($value) || (float) $conditions['order_amount'] >= (float) $value) {
                        return 0;
                    }
                    break;
                case 'maximum_weight':
                    if ((float) $conditions['weight'] <= (float) $value) {
                        return self::CONDITIONS[$condition];
                    }
                    break;
                case 'country_part_of':
                    if (self::isCountryPartOf($conditions['country'], $value)) {
                        return self::CONDITIONS[$condition];
                    }
                    break;
                default:
                    if ($conditions[$condition] === $value) {
                        return self::CONDITIONS[$condition];
                    }
            }

        }

        // consider unspecified conditions as valid
        if (! $conditionIsChecked) {
            return self::CONDITIONS['unspecified'];
        }

        // every order amount threshold was met
        if (in_array($condition, ['minimum_order_amount', 'maximum_order_amount'], true)) {
            return self::CONDITIONS[$condition];
        }

        // condition was checked, but not met
        return 0;
    }

    /**
     * @param string       $needle the country code (2-letter ISO)
     * @param string|array $haystackDefinition string denoting an existing array or array of countries (2-letter ISO)
     * @return bool whether the country is part of the haystack
     */
    private static function isCountryPartOf(string $needle, $haystackDefinition): bool
    {
        switch ($haystackDefinition) {
            case is_array($haystackDefinition):// TODO make country_part_of an array, possibly?
                return in_array($needle, $haystackDefinition, true);
            case CountryCodes::ZONE_EU:
                return in_array($needle, CountryCodes::EU_COUNTRIES);
            case CountryCodes::ZONE_ROW:
                return ! in_array($needle, CountryCodes::EU_COUNTRIES);
            default:
                return $needle === $haystackDefinition;
        }
    }
}
