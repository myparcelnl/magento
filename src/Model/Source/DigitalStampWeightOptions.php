<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MyParcelNL\Magento\Service\DigitalStampWeight;

/**
 * The digital stamp weight ranges of the default weight setting, the same ones the New Shipment form offers.
 *
 * @api
 */
class DigitalStampWeightOptions implements OptionSourceInterface
{
    private DigitalStampWeight $digitalStampWeight;

    public function __construct(DigitalStampWeight $digitalStampWeight)
    {
        $this->digitalStampWeight = $digitalStampWeight;
    }

    /**
     * Options getter
     *
     * @return array
     */
    public function toOptionArray()
    {
        return array_map(
            static function (array $option): array {
                return ['value' => $option['value'], 'label' => $option['label']];
            },
            $this->digitalStampWeight->options()
        );
    }
}
