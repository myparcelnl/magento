<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Block\System\Config\Form;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Service\Settings;
use MyParcelNL\Magento\Service\Settings\InsuranceAmountField;

/**
 * Renders one insurance amount as a number field bounded by the account's contract; see InsuranceAmountField.
 */
class InsuranceAmount extends Template implements NoteProviderInterface
{
    protected $_template = 'MyParcelNL_Magento::insurance_amount.phtml';

    private InsuranceAmountField $field;
    private Settings             $settings;

    private ?InsuranceRange $range    = null;
    private bool            $resolved = false;

    public function __construct(
        Context              $context,
        InsuranceAmountField $field,
        Settings             $settings,
        array                $data = []
    ) {
        parent::__construct($context, $data);
        $this->field    = $field;
        $this->settings = $settings;
    }

    /** Get the config path of the field this block renders. */
    public function getPath(): string
    {
        $field = (array) $this->getData('field');

        return (string) ($field['path'] ?? '');
    }

    public function getFieldHtmlId(): string
    {
        return $this->field->getFieldHtmlId($this->getPath());
    }

    public function getFieldName(): string
    {
        return $this->field->getFieldName($this->getPath());
    }

    /**
     * Get the scope name and id the admin is editing.
     *
     * @return array{0: string, 1: int}
     */
    public function getCurrentScope(): array
    {
        return $this->settings->getCurrentScopeFromRequest($this->getRequest());
    }

    public function getValue(): string
    {
        return $this->field->getValue($this->getPath(), ...$this->getCurrentScope());
    }

    public function isDisabled(): bool
    {
        return $this->field->isInherited($this->getPath(), ...$this->getCurrentScope());
    }

    public function getRange(): ?InsuranceRange
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $this->range    = $this->field->getRange($this->getPath(), ...$this->getCurrentScope());
        }

        return $this->range;
    }

    public function getValidationClass(): string
    {
        return $this->field->getValidationClass($this->getRange());
    }

    /** States the contract range beside the field; rendered by dynamic_settings.phtml, not here. */
    public function getNote(): string
    {
        return $this->field->getNote($this->getRange());
    }
}
