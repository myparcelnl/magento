<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

/**
 * The digital stamp weight ranges, and the weight to send for each.
 *
 * The ranges are the tiers the core API rounds a weight up to (DigitalStampRestWebservice::determineWeight).
 * `value` is not the upper bound: the 50-350 range sends 200. Read a range with `max`, send `value`.
 * Labels are translated here because i18n:collect-phrases only finds a literal argument.
 */
class DigitalStampWeight
{
    /**
     * The "No standard weight" choice: the export uses the 'Default weight' setting, or weighs the items
     * when that is also none. Pre-selected for a weightless order only.
     */
    public const NO_STANDARD_WEIGHT = 0;

    /**
     * @todo INT-1568 read the tiers from the API; capabilities give only one 0-2 kg weight range.
     *
     * @return array<int,array{max:int|null,value:int,label:\Magento\Framework\Phrase}>
     */
    public function options(): array
    {
        return [
            ['max' => null, 'value' => self::NO_STANDARD_WEIGHT, 'label' => __('No standard weight')],
            ['max' => 20,   'value' => 20,   'label' => __('0 - 20 gram')],
            ['max' => 50,   'value' => 50,   'label' => __('20 - 50 gram')],
            ['max' => 350,  'value' => 200,  'label' => __('50 - 350 gram')],
            ['max' => 2000, 'value' => 2000, 'label' => __('350 - 2000 gram')],
        ];
    }

    /** Get the weight to send for this many grams: NO_STANDARD_WEIGHT for 0 g; null above every range. */
    public function valueFor(int $grams): ?int
    {
        if (0 === $grams) {
            return self::NO_STANDARD_WEIGHT;
        }

        foreach ($this->options() as $option) {
            if (null !== $option['max'] && $grams <= $option['max']) {
                return $option['value'];
            }
        }

        return null;
    }
}
