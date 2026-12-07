<?php

declare(strict_types=1);

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Message\ManagerInterface;
use MyParcelNL\Magento\Controller\Adminhtml\Settings\CarrierConfigurationImport;
use MyParcelNL\Magento\Service\AccountSettings\Importer;
use MyParcelNL\Magento\Service\AccountSettings\Maintenance;
use MyParcelNL\Magento\Service\Config;

/** Skips the Backend Action constructor, which the test bootstrap stubs empty. */
final class FakeCarrierConfigurationImport extends CarrierConfigurationImport
{
    /** @var JsonFactory */
    protected $resultFactory;

    /** @var ManagerInterface */
    protected $messageManager;

    private RequestInterface $request;

    public function __construct(RequestInterface $request, JsonFactory $resultFactory, ManagerInterface $messageManager)
    {
        $this->request        = $request;
        $this->resultFactory  = $resultFactory;
        $this->messageManager = $messageManager;
    }

    public function getRequest()
    {
        return $this->request;
    }
}

/** @return array{controller: FakeCarrierConfigurationImport, response: ArrayObject, messages: ManagerInterface} */
function importControllerWhereTheRowChanges(bool $changed): array
{
    $response = new ArrayObject();

    $request = Mockery::mock(RequestInterface::class);
    $request->shouldReceive('getParam')->with('scope', 'default')->andReturn('default');
    $request->shouldReceive('getParam')->with('scopeId', 0)->andReturn(0);

    $json = Mockery::mock(Json::class);
    $json->shouldReceive('setData')->andReturnUsing(static function (array $data) use ($response, $json) {
        $response->exchangeArray($data);

        return $json;
    });
    $resultFactory = Mockery::mock(JsonFactory::class);
    $resultFactory->shouldReceive('create')->andReturn($json);

    $config = Mockery::mock(ScopeConfigInterface::class);
    $config->shouldReceive('getValue')->with(Config::XML_PATH_API_KEY, 'default', 0)->andReturn('live-key');

    $importer = Mockery::mock(Importer::class);
    $importer->shouldReceive('importFor')->once()->with('live-key')->andReturn($changed);

    $maintenance = Mockery::mock(Maintenance::class);
    $maintenance->shouldReceive('reconcile')->once();

    $messages   = Mockery::mock(ManagerInterface::class);
    $controller = new FakeCarrierConfigurationImport($request, $resultFactory, $messages);

    setPrivateProperty($controller, 'config', $config);
    setPrivateProperty($controller, 'importer', $importer);
    setPrivateProperty($controller, 'accountSettingsMaintenance', $maintenance);
    setPrivateProperty($controller, 'appConfig', Mockery::spy(ReinitableConfigInterface::class));
    setPrivateProperty($controller, 'typeListInterface', Mockery::spy(TypeListInterface::class));

    return ['controller' => $controller, 'response' => $response, 'messages' => $messages];
}

it('tells the button the row changed and leaves a message for the reloaded page', function () {
    $import = importControllerWhereTheRowChanges(true);
    $import['messages']->shouldReceive('addSuccessMessage')->once();

    $import['controller']->execute();

    expect($import['response']['success'])->toBeTrue()
        ->and($import['response']['changed'])->toBeTrue();
});

it('tells the button nothing changed and leaves no message, because the page does not reload', function () {
    $import = importControllerWhereTheRowChanges(false);
    $import['messages']->shouldNotReceive('addSuccessMessage');

    $import['controller']->execute();

    expect($import['response']['success'])->toBeTrue()
        ->and($import['response']['changed'])->toBeFalse();
});
