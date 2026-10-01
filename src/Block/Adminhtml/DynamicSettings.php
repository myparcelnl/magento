<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Element\BlockInterface;
use MyParcelNL\Magento\Block\System\Config\Form\NoteProviderInterface;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\Settings;
use MyParcelNL\Magento\Service\Settings\ConfigFormField;

/**
 * Block for rendering dynamic settings form.
 */
class DynamicSettings extends Template
{
    protected $_template = 'MyParcelNL_Magento::dynamic_settings.phtml';

    private Settings               $settings;
    private ObjectManagerInterface $objectManager;
    private Config                 $config;
    private Json                   $json;

    private ?array $currentScope = null;

    /** @var array<string, \Magento\Framework\View\Element\BlockInterface> keyed by frontend model and field path */
    private array $frontendModelBlocks = [];

    public function __construct(
        ObjectManagerInterface $objectManager,
        Context                $context,
        Config                 $config,
        Json                   $json,
        Settings               $settings,
        array                  $data = []
    )
    {
        parent::__construct($context, $data);
        $this->objectManager = $objectManager;
        $this->config        = $config;
        $this->json          = $json;
        $this->settings      = $settings;
    }

    /**
     * Get the url of the stylesheet
     *
     * @return string
     * @throws LocalizedException
     */
    public function getCssUrl(): string
    {
        return $this->_assetRepo->createAsset('MyParcelNL_Magento::css/config/dynamic_settings/style.css')->getUrl();
    }

    /** The form for the current scope's account. */
    public function getSections(): array
    {
        [$scopeName, $scopeId] = $this->getCurrentScope();

        return $this->settings->getSections($scopeName, $scopeId);
    }

    /** True when the current scope's capabilities could not be read, so no carrier shows. */
    public function isPermissive(): bool
    {
        [$scopeName, $scopeId] = $this->getCurrentScope();

        return $this->settings->isPermissive($scopeName, $scopeId);
    }

    /**
     * Get the current scope type name.
     *
     * @return string 'default', 'websites', or 'stores'
     */
    public function getCurrentScopeName(): string
    {
        return $this->getCurrentScope()[0];
    }

    /**
     * Determine the current scope from request parameters.
     *
     * @return array indexed array holding 'name' (at index 0) and 'id' (at index 1) of the current scope
     */
    public function getCurrentScope(): array
    {
        if (! isset($this->currentScope)) {
            $this->currentScope = $this->settings->getCurrentScopeFromRequest($this->getRequest());
        }

        return $this->currentScope;
    }

    /**
     * Check if a field should be visible in the current scope.
     *
     * @param array $field
     * @return bool
     */
    public function isFieldVisibleInCurrentScope(array $field): bool
    {
        return $this->settings->isFieldVisibleInScope($field, $this->getCurrentScopeName());
    }

    /**
     * Get the current value for a field.
     *
     * @param array $field
     * @return mixed
     */
    public function getFieldValue(array $field)
    {
        return $this->getConfigValueByPath($field['path']);
    }

    /**
     * Check if a field has a value explicitly set at the current scope.
     *
     * @param array $field
     * @return bool
     */
    public function hasOwnValue(array $field): bool
    {
        $path = $field['path'];
        [$scopeName, $scopeId] = $this->getCurrentScope();

        return $this->settings->hasOwnValue($path, $scopeName, $scopeId);
    }

    /**
     * Get options for a select field.
     *
     * @param array $field
     * @return array
     */
    public function getFieldOptions(array $field): array
    {
        if (! isset($field['source_model'])) {
            return [];
        }

        try {
            $sourceModel = $this->objectManager->get($field['source_model']);
            if (method_exists($sourceModel, 'toOptionArray')) {
                return $sourceModel->toOptionArray();
            }
        } catch (\Exception $e) {
            // Source model not found or error
        }

        return [];
    }

    /**
     * The option a select shows as chosen.
     *
     * A path with no value at all shows "0" when it can: with nothing selected the browser shows the
     * first option, usually Yes, and the next save would store it. Every reader takes a missing
     * value as off.
     *
     * @param mixed $value
     */
    public function getSelectedValue($value, array $options): string
    {
        if (null !== $value) {
            return (string) $value;
        }

        $values = [];

        foreach ($options as $option) {
            foreach (is_array($option['value'] ?? null) ? $option['value'] : [$option] as $choice) {
                $values[] = (string) ($choice['value'] ?? '');
            }
        }

        return in_array('', $values, true) || ! in_array('0', $values, true) ? '' : '0';
    }

    /**
     * Render a custom frontend model block.
     *
     * @param string $frontendModel
     * @param array  $field
     * @return string
     */
    public function renderFrontendModel(string $frontendModel, array $field = []): string
    {
        try {
            $block = $this->createFieldBlock($frontendModel, $field);
            $this->frontendModelBlocks[$this->frontendModelKey($frontendModel, $field)] = $block;

            return $block->toHtml();
        } catch (\Throwable $e) {
            return "<div class='message message-error'>{$this->_escaper->escapeHtml($e->getMessage())}</div>";
        }
    }

    /**
     * Get the note a frontend model computes at render time, for the template's note slot.
     *
     * Only answers after renderFrontendModel() has run for the same field: it reads the block that
     * call kept, so a block that failed to build yields no note instead of a second exception.
     */
    public function getFrontendModelNote(string $frontendModel, array $field = []): string
    {
        $block = $this->frontendModelBlocks[$this->frontendModelKey($frontendModel, $field)] ?? null;

        return $block instanceof NoteProviderInterface ? $block->getNote() : '';
    }

    /** Get the note of the field's `note_model` block; '' when it has none, is no note provider or fails. */
    public function getNoteFor(array $field): string
    {
        $noteModel = (string) ($field['note_model'] ?? '');

        if ('' === $noteModel) {
            return '';
        }

        try {
            $block = $this->createFieldBlock($noteModel, $field);

            if ($block instanceof NoteProviderInterface) {
                return $block->getNote();
            }

            Logger::warning('MyParcel: a settings note model is no note provider', ['note_model' => $noteModel]);
        } catch (\Throwable $exception) {
            Logger::warning('MyParcel: a settings note could not be rendered', LogContext::of($exception, ['note_model' => $noteModel]));
        }

        return '';
    }

    /**
     * Create the block of a field's frontend or note model, with the field set on it.
     *
     * @return DataObject&BlockInterface the layout creates an AbstractBlock, or throws
     */
    private function createFieldBlock(string $blockClass, array $field): DataObject
    {
        /** @var DataObject&BlockInterface $block */
        $block = $this->getLayout()->createBlock($blockClass);
        $block->setData('field', $field);

        return $block;
    }

    private function frontendModelKey(string $frontendModel, array $field): string
    {
        return $frontendModel . '|' . ($field['path'] ?? '');
    }

    /**
     * Get the unique HTML ID for a field.
     *
     * @param array $field
     * @return string
     */
    public function getFieldHtmlId(array $field): string
    {
        return ConfigFormField::getHtmlId($field['path']);
    }

    /**
     * Get the form field name for a field.
     *
     * @param array $field
     * @return string
     */
    public function getFieldName(array $field): string
    {
        return ConfigFormField::getName($field['path']);
    }

    /**
     * Check if dependencies are met for a field.
     *
     * @param array $field
     * @return bool
     */
    public function areDependenciesMet(array $field): bool
    {
        if (empty($field['depends'])) {
            return true;
        }

        foreach ($field['depends'] as $dependency) {
            $depPath  = $dependency['field'];
            $depValue = $dependency['value'];

            $currentValue = $this->getConfigValueByPath($depPath);

            if ((string) $currentValue !== (string) $depValue) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get a config value by path for dependency checking.
     *
     * @param string $path
     * @return mixed
     */
    private function getConfigValueByPath(string $path)
    {
        [$scopeName, $scopeId] = $this->getCurrentScope();

        return $this->config->getScopedConfig($path, $scopeName, $scopeId);
    }

    /**
     * Get JSON-encoded dependencies for JavaScript.
     *
     * @param array $field
     * @return string
     */
    public function getDependenciesJson(array $field): string
    {
        if (! isset($field['depends']) || empty($field['depends'])) {
            return '[]';
        }

        $dependencies = [];
        foreach ($field['depends'] as $dependency) {
            $dependencies[] = [
                'field' => $this->getFieldHtmlId(['path' => $dependency['field']]),
                'value' => $dependency['value'],
            ];
        }

        return $this->json->serialize($dependencies);
    }
}
