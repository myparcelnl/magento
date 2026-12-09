<?php

declare(strict_types=1);

it('fails open for a store with no api key rather than stopping the page', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern('/No MyParcel API key for store 7/'));

    $capabilitiesSetup = makeCapabilitiesProvider();
    $lookup            = capabilitiesLookupOver($capabilitiesSetup['provider'], '');

    expect($lookup->forRequest(7, 'NL')->isPermissive())->toBeTrue()
        ->and($lookup->forRequest(7, 'NL', 'package')->isPermissive())->toBeTrue()
        ->and($lookup->answeredPermissively())->toBeTrue()
        ->and($capabilitiesSetup['history'])->toHaveCount(0);
});

it('asks once for two stores that share one api key', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $capabilitiesSetup = makeCapabilitiesProvider([new GuzzleHttp\Psr7\Response(200, [], capabilitiesBody([capabilityResult()]))]);
    $lookup            = capabilitiesLookupOver($capabilitiesSetup['provider']);

    $lookup->forRequest(1, 'NL');
    $lookup->forRequest(2, 'NL');

    expect($capabilitiesSetup['history'])->toHaveCount(1)
        ->and($lookup->answeredPermissively())->toBeFalse();
});

it('never asks capabilities without a country', function () {
    // A queued answer, so a request would succeed and show in the history instead of failing open.
    $capabilitiesSetup = makeCapabilitiesProvider([new GuzzleHttp\Psr7\Response(200, [], capabilitiesBody([capabilityResult()]))]);
    $lookup            = capabilitiesLookupOver($capabilitiesSetup['provider']);

    expect($lookup->forRequest(1, '')->isPermissive())->toBeTrue()
        ->and($lookup->forApiKeyRequest(CAPABILITIES_TEST_API_KEY, '', 'package')->isPermissive())->toBeTrue()
        ->and($capabilitiesSetup['history'])->toHaveCount(0);
});

it('answers permissively, without a request, for a package type the API has no name for', function () {
    // A queued answer, so a request would succeed and show in the history.
    $capabilitiesSetup = makeCapabilitiesProvider([new GuzzleHttp\Psr7\Response(200, [], capabilitiesBody([capabilityResult()]))]);
    $lookup            = capabilitiesLookupOver($capabilitiesSetup['provider']);

    expect($lookup->forRequest(1, 'NL', 'hovercraft')->isPermissive())->toBeTrue()
        ->and($capabilitiesSetup['history'])->toHaveCount(0);
});
