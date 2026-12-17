<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\ShipmentApiClientFactory;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Api\ShipmentApi;

it('sends the API feature flags on every request of the ShipmentApi client', function () {
    $factory = Mockery::mock(ShipmentApiClientFactory::class);
    // Without it the API refuses no_tracking on a shipment and still offers the deprecated tracked.
    $factory->shouldReceive('create')
        ->once()
        ->with('test-key', Mockery::type('string'), Mockery::on(static fn (array $headers): bool => 'true' === ($headers['x-dmp-no-tracking'] ?? null)))
        ->andReturn(Mockery::mock(ShipmentApi::class));

    (new ShipmentApiProvider(createConfig(), createUserAgent(), $factory))->clientFor('test-key');
});

it('builds one client per api key', function () {
    $provider = createShipmentApiProvider(createConfig());

    expect($provider->clientFor('test-key'))->toBe($provider->clientFor('test-key'))
        ->and($provider->clientFor('other-key'))->not->toBe($provider->clientFor('test-key'));
});

it('sends the API feature flags on the label and return requests too', function () {
    $di = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
    $headers = $di->xpath(
        "//virtualType[@name='MyParcelNL\\Magento\\Service\\Export\\HttpClient']/arguments/argument[@name='config']/item[@name='headers']"
    );

    expect($headers)->toHaveCount(1)
        ->and((string) $headers[0]->attributes('xsi', true)['type'])->toBe('const')
        ->and(constant(trim((string) $headers[0])))->toBe(Config::API_FEATURE_FLAGS);
});
