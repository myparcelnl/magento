<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\CartShippingRules;

const CART_RULES_AGE_CHECK_PATH            = 'myparcelnl_magento_postnl_settings/default_options/age_check_active';
const CART_RULES_AGE_CHECK_FROM_PRICE_PATH = 'myparcelnl_magento_postnl_settings/default_options/age_check_from_price';
const CART_RULES_PRIORITY_PATH             = 'myparcelnl_magento_postnl_settings/mailbox/priority_delivery_active';
const CART_RULES_LOCKERS_PATH              = 'myparcelnl_magento_general/shipping_methods/exclude_parcel_lockers';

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
        configAnswering(static fn(string $path) => $config[$path] ?? null),
        productAttributesFor($rows, $loads)
    );
}
