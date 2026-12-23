<?php

declare(strict_types=1);

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Controller\Adminhtml\Settings\CarrierConfigurationImport;
use MyParcelNL\Magento\Service\AccountSettings\Importer;
use MyParcelNL\Magento\Service\AccountSettings\Maintenance;
use MyParcelNL\Magento\Service\Config;

/** The test bootstrap stubs the Backend Action empty, so the request and message manager its Context would give are set here. */
final class FakeCarrierConfigurationImport extends CarrierConfigurationImport
{
    /** @var JsonFactory */
    protected $resultFactory;

    /** @var ManagerInterface */
    protected $messageManager;

    private RequestInterface $request;

    public function __construct(RequestInterface $request, ManagerInterface $messageManager, array $collaborators)
    {
        parent::__construct(Mockery::mock(Context::class), ...$collaborators);

        $this->request        = $request;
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
    $controller = new FakeCarrierConfigurationImport($request, $messages, [
        $config,
        $resultFactory,
        Mockery::spy(TypeListInterface::class),
        Mockery::spy(ReinitableConfigInterface::class),
        $importer,
        $maintenance,
        Mockery::mock(StoreManagerInterface::class),
    ]);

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
