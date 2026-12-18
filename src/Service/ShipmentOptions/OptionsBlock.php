<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use Magento\Backend\Block\Template;
use Magento\Framework\View\LayoutInterface;
use MyParcelNL\Magento\ViewModel\ShipmentOptionsForm;

/** The option checkboxes of one package block, the part of the options modal that a refresh replaces. */
class OptionsBlock
{
    private LayoutInterface $layout;

    public function __construct(LayoutInterface $layout)
    {
        $this->layout = $layout;
    }

    /** @param array<string,array{checked:bool,disabled:bool,greyed:bool}> $states */
    public function render(ShipmentOptionsForm $form, string $carrier, string $packageType, array $states, bool $emptyAnswer): string
    {
        return $this->layout
            ->createBlock(Template::class)
            ->setTemplate('MyParcelNL_Magento::shipment_options/options.phtml')
            ->setData('options_form', $form)
            ->setData('carrier', $carrier)
            ->setData('package_type', $packageType)
            ->setData('states', $states)
            ->setData('initial', $form->tickedOptions($carrier, $packageType))
            ->setData('empty_answer', $emptyAnswer)
            ->toHtml();
    }
}
