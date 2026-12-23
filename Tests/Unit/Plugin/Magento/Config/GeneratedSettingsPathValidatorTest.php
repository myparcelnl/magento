<?php

declare(strict_types=1);

use Magento\Config\Model\Config\PathValidator;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Plugin\Magento\Config\GeneratedSettingsPathValidator;
use MyParcelNL\Magento\Service\ApiAccessToken\TokenService;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Settings;

const OFFERED_PATH = 'myparcelnl_magento_postnl_settings/delivery/active';

/**
 * The plugin with one website (1) and one store (2). $offeredAt names the scopes whose form offers
 * OFFERED_PATH, and every form offers $everywhere.
 *
 * @param string[] $offeredAt
 * @param string[] $everywhere
 */
function pathValidatorPlugin(array $offeredAt = ['stores'], array $everywhere = []): GeneratedSettingsPathValidator
{
    $settings = Mockery::mock(Settings::class);

    foreach (['default' => 0, 'websites' => 1, 'stores' => 2] as $scopeName => $scopeId) {
        $settings->shouldReceive('getAllFieldPaths')->with($scopeName, $scopeId)->andReturn(
            in_array($scopeName, $offeredAt, true) ? array_merge($everywhere, [OFFERED_PATH]) : $everywhere
        );
    }

    return new GeneratedSettingsPathValidator($settings, Mockery::mock(StoreManagerInterface::class, [
        'getWebsites' => [Mockery::mock(['getId' => '1'])],
        'getStores'   => [Mockery::mock(['getId' => '2'])],
    ]));
}

/** Validates $path, and says whether Magento's own validator was asked. */
function validateWithPlugin(GeneratedSettingsPathValidator $plugin, string $path): bool
{
    return validatePath($plugin, $path)['proceeded'];
}

/** @return array{result: mixed, proceeded: bool} */
function validatePath(GeneratedSettingsPathValidator $plugin, string $path): array
{
    $proceeded = false;

    $result = $plugin->aroundValidate(Mockery::mock(PathValidator::class), static function () use (&$proceeded): string {
        $proceeded = true;

        return 'answered by Magento';
    }, $path);

    return ['result' => $result, 'proceeded' => $proceeded];
}

it('accepts a path that the form offers at any one scope', function (string $scopeName) {
    expect(validatePath(pathValidatorPlugin([$scopeName]), OFFERED_PATH))
        ->toBe(['result' => true, 'proceeded' => false]);
})->with(['default', 'websites', 'stores']);

it('leaves a path no form offers to Magento', function () {
    expect(validateWithPlugin(pathValidatorPlugin(), 'myparcelnl_magento_general/api/kye'))->toBeTrue();
});

it('leaves the stored account row and the token hash to Magento, even when the form offers them', function (string $path) {
    expect(validateWithPlugin(pathValidatorPlugin([], [$path]), $path))->toBeTrue();
})->with([
    'account row' => [Config::XML_PATH_ACCOUNT_SETTINGS . 'abc123'],
    'token hash'  => [TokenService::CONFIG_PATH],
]);

it('builds no form for a path outside the MyParcel sections', function () {
    $plugin = new GeneratedSettingsPathValidator(
        Mockery::mock(Settings::class)->shouldNotReceive('getAllFieldPaths')->getMock(),
        Mockery::mock(StoreManagerInterface::class)
    );

    expect(validateWithPlugin($plugin, 'general/locale/code'))->toBeTrue();
});
