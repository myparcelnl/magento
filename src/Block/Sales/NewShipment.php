<?php

declare(strict_types=1);

/**
 * The class to provide functions for new_shipment.phtml
 *
 * If you want to add improvements, please create a fork in our GitHub:
 * https://github.com/myparcelnl
 *
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release v0.1.0
 */

namespace MyParcelNL\Magento\Block\Sales;

use Magento\Backend\Block\Template\Context;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Registry;
use Magento\Sales\Block\Adminhtml\Items\AbstractItems;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Service\Weight;

/**
 * The admin New Shipment form. The form data comes from Service\NewShipment\FormData; the template
 * must call getFormCarriers() before hasUnverifiedCapabilities().
 */
class NewShipment extends AbstractItems
{
    private FormData $formData;

    private NewShipmentForm $form;

    private Config $configService;

    public function __construct(
        Context                     $context,
        StockRegistryInterface      $stockRegistry,
        StockConfigurationInterface $stockConfiguration,
        Registry                    $registry,
        CapabilitiesLookup          $capabilityLookup,
        DigitalStampWeight          $digitalStampWeight,
        Weight                      $weightService,
        Config                      $configService,
        NewShipmentForm             $form
    )
    {
        $order = $registry->registry('current_shipment')->getOrder();

        // Built with new: FormData and DefaultOptions take the order, which DI cannot supply.
        $this->formData = new FormData(
            $order,
            $capabilityLookup,
            $digitalStampWeight,
            $weightService,
            new DefaultOptions($order)
        );
        $this->configService = $configService;
        $this->form          = $form;

        parent::__construct($context, $stockRegistry, $stockConfiguration, $registry);
    }

    /** Check whether the carrier's settings turn this option ('signature', 'only_recipient') on by default. */
    public function hasDefaultOption(string $option, string $carrier): bool
    {
        return $this->formData->hasDefaultOption($option, $carrier);
    }

    /** Get the order weight in grams, or the digital stamp default weight for a weightless order. */
    public function getDigitalStampWeight(): int
    {
        return $this->formData->getDigitalStampWeight();
    }

    /** Get the package type name to pre-select; see FormData::getPackageTypeName(). */
    public function getPackageTypeName(): string
    {
        return $this->formData->getPackageTypeName();
    }

    /** Get the carrier name to pre-select. */
    public function getCarrier(): string
    {
        return $this->formData->getCarrier();
    }

    /** Check whether an answer of this render was a fallback, not the account's own. Call getFormCarriers() first. */
    public function hasUnverifiedCapabilities(): bool
    {
        return $this->formData->hasUnverifiedCapabilities();
    }

    /**
     * Get the whole form: the carriers, their package types, and per package type its fields.
     *
     * @return array<int,array{name:string,human:string,packageTypes:array}>
     */
    public function getFormCarriers(): array
    {
        return $this->formData->getFormCarriers();
    }

    /** Get the human labels of the form. */
    public function getNewShipmentForm(): NewShipmentForm
    {
        return $this->form;
    }

    /** Check whether the export sends whole orders (PPS) instead of shipments. */
    public function isOrderManagementEnabled(): bool
    {
        return Config::EXPORT_MODE_PPS === $this->configService->getExportMode();
    }
}
