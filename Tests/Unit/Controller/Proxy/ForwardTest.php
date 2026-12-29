<?php

declare(strict_types=1);

use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\Controller\Result\Raw;
use MyParcelNL\Magento\Controller\Proxy\Forward;
use MyParcelNL\Magento\Service\Proxy\CorsHandler;
use MyParcelNL\Magento\Service\Proxy\Forwarder;

function makeForward(array $headers, string $method = 'GET'): array
{
    $request = mockProxyRequest($method, $headers);

    $cors = Mockery::mock(CorsHandler::class);
    $cors->shouldReceive('getRequestOrigin')->with($request)->andReturn($headers['Origin'] ?? ($headers['Referer'] ?? ''));

    $forwarder = Mockery::mock(Forwarder::class);
    $response  = makeProxyResponse();

    return [
        'controller' => new Forward($request, $response, $forwarder, $cors),
        'request'    => $request,
        'cors'       => $cors,
        'forwarder'  => $forwarder,
        'response'   => $response,
    ];
}

it('answers with a response that Magento does not treat as a page', function (
    string $method,
    string $origin,
    bool $allowed
) {
    $forwardSetup = makeForward(['Origin' => $origin], $method);

    $result = new Raw();
    $result->setContents('{"answer":true}');
    $forwardSetup['cors']->shouldReceive('isPreflight')->andReturn('OPTIONS' === $method);
    $forwardSetup['cors']->shouldReceive('buildPreflightResponse')->andReturn($result);
    $forwardSetup['cors']->shouldReceive('isAllowedOrigin')->andReturn($allowed);
    $forwardSetup['cors']->shouldReceive('buildForbidden')->andReturn($result);
    $forwardSetup['forwarder']->shouldReceive('forward')->andReturn($result);
    $forwardSetup['cors']->shouldReceive('applyCorsHeaders')->andReturn($result);

    $response = $forwardSetup['controller']->execute();

    expect($response)->toBeInstanceOf(NotCacheableInterface::class)
        ->and($response->getBody())->toBe('{"answer":true}');
})->with([
    'preflight' => ['OPTIONS', 'https://shop.test', true],
    'forwarded' => ['POST', 'https://shop.test', true],
    'forbidden' => ['POST', 'https://evil.test', false],
]);

it('sends no-cache headers unless the upstream answer sets its own', function (?string $upstream, string $expected) {
    $forwardSetup = makeForward(['Origin' => 'https://evil.test']);

    $result = new Raw();
    $result->setHttpResponseCode(403);
    if ($upstream) {
        $result->setHeader('Cache-Control', $upstream, true);
    }
    $forwardSetup['cors']->shouldReceive('isPreflight')->andReturn(false);
    $forwardSetup['cors']->shouldReceive('isAllowedOrigin')->andReturn(false);
    $forwardSetup['cors']->shouldReceive('buildForbidden')->andReturn($result);

    $response = $forwardSetup['controller']->execute();

    expect($response->getHttpResponseCode())->toBe(403)
        ->and($response->getHeader('Cache-Control')->getFieldValue())->toContain($expected);
})->with([
    'no upstream header' => [null, 'no-store'],
    'upstream header'    => ['max-age=60', 'max-age=60'],
]);

it('delegates preflight handling to CorsHandler regardless of origin', function () {
    $f = makeForward(['Origin' => 'https://shop.test'], 'OPTIONS');

    $preflight = Mockery::mock(Raw::class);
    $f['cors']->shouldReceive('isPreflight')->with($f['request'])->andReturn(true);
    $f['cors']->shouldReceive('buildPreflightResponse')
        ->with($f['request'], 'https://shop.test')
        ->once()
        ->andReturn($preflight);
    $f['cors']->shouldNotReceive('isAllowedOrigin');
    $f['forwarder']->shouldNotReceive('forward');
    $preflight->shouldReceive('renderResult')->with($f['response'])->once();

    expect($f['controller']->execute())->toBe($f['response']);
});

it('returns the preflight response as-is for a disallowed origin (CorsHandler builds the 403)', function () {
    $f = makeForward(['Origin' => 'https://evil.test'], 'OPTIONS');

    $forbidden = Mockery::mock(Raw::class);
    $f['cors']->shouldReceive('isPreflight')->with($f['request'])->andReturn(true);
    $f['cors']->shouldReceive('buildPreflightResponse')
        ->with($f['request'], 'https://evil.test')
        ->once()
        ->andReturn($forbidden);
    $f['forwarder']->shouldNotReceive('forward');
    $forbidden->shouldReceive('renderResult')->with($f['response'])->once();

    expect($f['controller']->execute())->toBe($f['response']);
});

it('forwards and applies CORS headers for an actual request from an allowed origin', function () {
    $f = makeForward(['Origin' => 'https://shop.test'], 'GET');

    $forwarded   = Mockery::mock(Raw::class);
    $withHeaders = Mockery::mock(Raw::class);
    $f['cors']->shouldReceive('isPreflight')->with($f['request'])->andReturn(false);
    $f['cors']->shouldReceive('isAllowedOrigin')->with('https://shop.test')->andReturn(true);
    $f['forwarder']->shouldReceive('forward')->with($f['request'])->once()->andReturn($forwarded);
    $f['cors']->shouldReceive('applyCorsHeaders')
        ->with($forwarded, 'https://shop.test')
        ->once()
        ->andReturn($withHeaders);
    $withHeaders->shouldReceive('renderResult')->with($f['response'])->once();

    expect($f['controller']->execute())->toBe($f['response']);
});

it('rejects an actual request from a disallowed origin via CorsHandler::buildForbidden, without forwarding', function () {
    $f = makeForward(['Origin' => 'https://evil.test'], 'GET');

    $forbidden = Mockery::mock(Raw::class);
    $f['cors']->shouldReceive('isPreflight')->with($f['request'])->andReturn(false);
    $f['cors']->shouldReceive('isAllowedOrigin')->with('https://evil.test')->andReturn(false);
    $f['cors']->shouldReceive('buildForbidden')->once()->andReturn($forbidden);
    $f['forwarder']->shouldNotReceive('forward');
    $f['cors']->shouldNotReceive('applyCorsHeaders');
    $forbidden->shouldReceive('renderResult')->with($f['response'])->once();

    expect($f['controller']->execute())->toBe($f['response']);
});

it('rejects an actual request with no Origin and no Referer without forwarding', function () {
    $f = makeForward([], 'GET');

    $forbidden = Mockery::mock(Raw::class);
    $f['cors']->shouldReceive('isPreflight')->with($f['request'])->andReturn(false);
    $f['cors']->shouldReceive('isAllowedOrigin')->with('')->andReturn(false);
    $f['cors']->shouldReceive('buildForbidden')->once()->andReturn($forbidden);
    $f['forwarder']->shouldNotReceive('forward');
    $forbidden->shouldReceive('renderResult')->with($f['response'])->once();

    expect($f['controller']->execute())->toBe($f['response']);
});

it('validateForCsrf is permissive and createCsrfValidationException returns null', function () {
    $f = makeForward([]);

    expect($f['controller']->validateForCsrf($f['request']))->toBeTrue();
    expect($f['controller']->createCsrfValidationException($f['request']))->toBeNull();
});
