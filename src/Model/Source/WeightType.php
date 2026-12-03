<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class WeightType implements OptionSourceInterface
{
    public const GRAM = 'gram';
    public const KILO = 'kilo';

    /**
     * Options getter
     *
     * @return array
     */
    public function toOptionArray()
    {
        return [['value' => self::GRAM, 'label' => __('Gram')], ['value' => self::KILO, 'label' => __('Kilo')]];
    }

    /**
     * Get options in "key-value" format
     *
     * @return array
     */
    public function toArray()
    {
        return [self::GRAM => __('Gram'), self::KILO => __('Kilo')];
    }
}
