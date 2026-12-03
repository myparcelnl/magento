<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Magento\Service\Settings;
use MyParcelNL\Magento\Service\Settings\InsuranceAmountField;

const POSTNL_LOCAL_AMOUNT_PATH = 'myparcelnl_magento_postnl_settings/default_options/insurance_local_amount';
const DEFAULT_INSURANCE_SCOPE   = [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0];

/**
 * @param array<string, string> $rowsByPath the stored account settings rows
 * @param array{0: string, 1: int} $scope where the stored value and the own-value answer apply
 */
function buildInsuranceAmountField(
    array  $rowsByPath,
    array  $scope = [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0],
    bool   $hasOwnValue = true,
    string $storedValue = '',
    string $path = POSTNL_LOCAL_AMOUNT_PATH
): InsuranceAmountField {
    $config = createConfig([], [], [], [
        $scope[0] => [$scope[1] => [
            Config::XML_PATH_API_KEY => 'live-key',
            $path                    => $storedValue,
        ]],
    ]);

    $settings = Mockery::mock(Settings::class);
    $settings->shouldReceive('hasOwnValue')->with($path, $scope[0], $scope[1])->andReturn($hasOwnValue);

    return new InsuranceAmountField(
        new ContractDefinitions(mockScopeConfig($rowsByPath), new Fingerprint(), $config),
        $settings,
        $config
    );
}

/**
 * @param array<string, string> $rowsByPath the stored account settings rows
 */
function resolveInsuranceRange(array $rowsByPath, string $path = POSTNL_LOCAL_AMOUNT_PATH): ?InsuranceRange
{
    return buildInsuranceAmountField($rowsByPath, DEFAULT_INSURANCE_SCOPE, true, '', $path)
        ->getRange($path, ...DEFAULT_INSURANCE_SCOPE);
}


it('states the contract range on the field', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([contractDefinitionItem()]),
    ]);

    expect($range->min())->toBe(0)
        ->and($range->max())->toBe(5000);
});

it('emits the contract range as the field range', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([contractDefinitionItem()]),
    ]);

    expect(buildInsuranceAmountField([])->getValidationClass($range))
        ->toBe('validate-number validate-zero-or-greater validate-number-range number-range-0-5000');
});

it('keeps zero enterable below an optional contract minimum, leaving the gap to the save', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([
            contractDefinitionItem([
                'options' => capabilityOptions(['insurance' => [
                    'min' => ['amount' => 10000],
                    'max' => ['amount' => 250000],
                ]]),
            ]),
        ]),
    ]);

    expect(buildInsuranceAmountField([])->getValidationClass($range))
        ->toBe('validate-number validate-zero-or-greater validate-number-range number-range-0-2500')
        ->and($range->allows(0))->toBeTrue()
        ->and($range->allows(50))->toBeFalse();
});

it('floors the field at the minimum when the contract requires insurance', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([
            contractDefinitionItem([
                'options' => capabilityOptions(['insurance' => [
                    'isRequired' => true,
                    'min'        => ['amount' => 10000],
                    'max'        => ['amount' => 250000],
                ]]),
            ]),
        ]),
    ]);

    expect(buildInsuranceAmountField([])->getValidationClass($range))
        ->toBe('validate-number validate-zero-or-greater validate-number-range number-range-100-2500')
        ->and($range->allows(0))->toBeFalse();
});

it('validates as a plain number when no bound could be resolved', function () {
    $range = resolveInsuranceRange([]);

    expect($range)->toBeNull()
        ->and(buildInsuranceAmountField([])->getValidationClass($range))->toBe('validate-number validate-zero-or-greater');
});

it('finds the UPS Standard range from the upsstandard settings path', function () {
    $upsPath = 'myparcelnl_magento_upsstandard_settings/default_options/insurance_local_amount';

    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([
            contractDefinitionItem([
                'carrier' => 'UPS_STANDARD',
                'options' => capabilityOptions(['insurance' => [
                    'min' => ['amount' => 0],
                    'max' => ['amount' => 100000],
                ]]),
            ]),
        ]),
    ], $upsPath);

    expect($range->max())->toBe(1000);
});

it('has no bound for a path that is not an insurance amount', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([contractDefinitionItem()]),
    ], 'myparcelnl_magento_postnl_settings/default_options/insurance_percentage');

    expect($range)->toBeNull();
});

it('names the field the way the settings form posts it', function () {
    $field = buildInsuranceAmountField([]);

    // The template appends [value], exactly as dynamic_settings.phtml does for its own controls.
    expect($field->getFieldName(POSTNL_LOCAL_AMOUNT_PATH))->toBe('config[' . POSTNL_LOCAL_AMOUNT_PATH . ']')
        ->and($field->getFieldHtmlId(POSTNL_LOCAL_AMOUNT_PATH))
        ->toBe('myparcelnl_magento_postnl_settings_default_options_insurance_local_amount');
});

it('greys the field out at a scope that inherits its value', function () {
    $storeScope = [ScopeInterface::SCOPE_STORES, 3];

    $inheriting = buildInsuranceAmountField([], $storeScope, false);
    $own        = buildInsuranceAmountField([], $storeScope, true);

    expect($inheriting->isInherited(POSTNL_LOCAL_AMOUNT_PATH, ...$storeScope))->toBeTrue()
        ->and($own->isInherited(POSTNL_LOCAL_AMOUNT_PATH, ...$storeScope))->toBeFalse();
});

it('shows the value stored at the scope being edited', function () {
    $storeScope = [ScopeInterface::SCOPE_STORES, 3];

    expect(buildInsuranceAmountField([], $storeScope, true, '250')->getValue(POSTNL_LOCAL_AMOUNT_PATH, ...$storeScope))
        ->toBe('250');
});

it('states the optional contract range as the field note', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([
            contractDefinitionItem([
                'options' => capabilityOptions(['insurance' => [
                    'min' => ['amount' => 10000],
                    'max' => ['amount' => 250000],
                ]]),
            ]),
        ]),
    ]);

    expect(buildInsuranceAmountField([])->getNote($range))
        ->toContain('100')
        ->toContain('2500')
        ->toContain('Enter 0 to switch insurance off.');
});

it('says insurance cannot be switched off when the contract requires it', function () {
    $range = resolveInsuranceRange([
        settingsPathFor('live-key') => accountSettingsRow([
            contractDefinitionItem([
                'options' => capabilityOptions(['insurance' => [
                    'isRequired' => true,
                    'min'        => ['amount' => 10000],
                    'max'        => ['amount' => 250000],
                ]]),
            ]),
        ]),
    ]);

    expect(buildInsuranceAmountField([])->getNote($range))
        ->toContain('100')
        ->toContain('2500')
        ->toContain('cannot be switched off')
        ->not->toContain('Enter 0');
});

it('says any amount is accepted when no bound could be resolved', function () {
    $range = resolveInsuranceRange([]);

    expect(buildInsuranceAmountField([])->getNote($range))
        ->toContain('could not be retrieved')
        ->not->toContain('Your contract allows');
});
