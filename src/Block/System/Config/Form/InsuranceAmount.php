<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Block\System\Config\Form;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Service\Settings;
use MyParcelNL\Magento\Service\Settings\ConfigFormField;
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

    /** Get the HTML id of the field, from its config path. */
    public function getFieldHtmlId(): string
    {
        return ConfigFormField::getHtmlId($this->getPath());
    }

    /** Get the form name of the field, as config[<path>]. */
    public function getFieldName(): string
    {
        return ConfigFormField::getName($this->getPath());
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

    /** Get the value stored at the current scope, or ''. */
    public function getValue(): string
    {
        return $this->field->getValue($this->getPath(), ...$this->getCurrentScope());
    }

    /** Check whether the field inherits its value at the current scope. */
    public function isDisabled(): bool
    {
        return $this->field->isInherited($this->getPath(), ...$this->getCurrentScope());
    }

    /** Get the insurance range of the carrier, or null when none resolves. */
    public function getRange(): ?InsuranceRange
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $this->range    = $this->field->getRange($this->getPath(), ...$this->getCurrentScope());
        }

        return $this->range;
    }

    /** Get the Magento validation classes for this field. */
    public function getValidationClass(): string
    {
        return $this->field->getValidationClass($this->getRange());
    }

    /** Get the note that states the contract range beside the field; dynamic_settings.phtml renders it. */
    public function getNote(): string
    {
        return $this->field->getNote($this->getRange());
    }
}
