<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\Config;

const CART_RULES_AGE_CHECK_PATH            = Config::XML_PATH_POSTNL_SETTINGS . 'default_options/age_check_active';
const CART_RULES_AGE_CHECK_FROM_PRICE_PATH = Config::XML_PATH_POSTNL_SETTINGS . 'default_options/age_check_from_price';
const CART_RULES_PRIORITY_PATH             = Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/priority_delivery_active';
const CART_RULES_LOCKERS_PATH              = Config::XML_PATH_GENERAL . 'shipping_methods/exclude_parcel_lockers';

/**
 * A CartShippingRules over a config map and product attribute rows.
 *
 * A forced option is one the order gets whatever the shopper picks. A product value decides when a
 * product has one; only when none has, the carrier's default option decides.
 *
 * @param array<string,mixed>             $config full config path => value
 * @param array<int,array<string,string>> $rows   product id => myparcel_* attribute => value
 */
function createCartShippingRules(array $config, array $rows = [], ?array &$loads = null): CartShippingRules
{
    return new CartShippingRules(
        configAnswering(static fn(string $path) => readConfigTree($config, $path)),
        productAttributesFor($rows, $loads)
    );
}
