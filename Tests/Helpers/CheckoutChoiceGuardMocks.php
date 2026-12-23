<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\CheckoutChoiceGuard;

/** A CheckoutChoiceGuard that keeps every choice, for tests of the code around it. */
function passingCheckoutChoiceGuard(): CheckoutChoiceGuard
{
    $guard = Mockery::mock(CheckoutChoiceGuard::class);
    $guard->shouldReceive('keepOffered')->andReturnUsing(static fn ($quote, $country, array $choice) => $choice);

    return $guard;
}
