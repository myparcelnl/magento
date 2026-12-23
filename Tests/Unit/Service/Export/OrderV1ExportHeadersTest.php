<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Model\MyParcelRequest;

afterEach(function () {
    MyParcelRequest::setCurlFactory(null);
});

it('sends the API feature flags on the order request', function () {
    $run = runOrderV1Chunk(['100000001' => buildOrderV1Order('100000001')], createOrdersAnswer(['100000001']));

    expect($run['headers']['orders'][0])->toMatchArray(Config::API_FEATURE_FLAGS);
});
