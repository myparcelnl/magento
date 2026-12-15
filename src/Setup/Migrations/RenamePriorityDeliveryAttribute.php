<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Setup\Migrations;

use Magento\Catalog\Model\Product;
use Magento\Eav\Setup\EavSetup;

/**
 * Names the product attribute myparcel_priority_delivery after the shipment option it turns on.
 *
 * Replaces a stored text only while it is the old default, so a label a merchant changed stays.
 * Safe to run again.
 */
class RenamePriorityDeliveryAttribute
{
    public const ATTRIBUTE = 'myparcel_priority_delivery';
    public const LABEL     = 'Priority delivery';
    public const NOTE      = 'When enabled, the priority delivery checkbox will be shown in the checkout when this product is in the cart, even when the general priority delivery setting is off.';

    private const OLD_TEXTS = [
        'frontend_label' => '24 hour priority',
        'note'           => 'When enabled, the 24 hour priority checkbox will be shown in the checkout when this product is in the cart, even when the general priority delivery setting is off.',
    ];

    private const NEW_TEXTS = [
        'frontend_label' => self::LABEL,
        'note'           => self::NOTE,
    ];

    public function run(EavSetup $eavSetup): void
    {
        foreach (self::OLD_TEXTS as $field => $oldText) {
            if ($oldText !== $eavSetup->getAttribute(Product::ENTITY, self::ATTRIBUTE, $field)) {
                continue;
            }

            $eavSetup->updateAttribute(Product::ENTITY, self::ATTRIBUTE, $field, self::NEW_TEXTS[$field]);
        }
    }
}
