<?php

declare(strict_types=1);

use Magento\Eav\Model\Config as EavConfig;
use MyParcelNL\Magento\Service\Settings\WeightTypeNoteText;

/**
 * @param null|bool $isScopeGlobal null means the attribute does not exist; $throws makes the read fail
 */
function buildWeightTypeNoteText(?bool $isScopeGlobal, bool $throws = false): WeightTypeNoteText
{
    $eavConfig = Mockery::mock(EavConfig::class);

    if ($throws) {
        $eavConfig->shouldReceive('getAttribute')->andThrow(new RuntimeException('no eav here'));
    } elseif (null === $isScopeGlobal) {
        $eavConfig->shouldReceive('getAttribute')->andReturn(null);
    } else {
        $attribute = Mockery::mock(Magento\Catalog\Model\ResourceModel\Eav\Attribute::class);
        $attribute->shouldReceive('isScopeGlobal')->andReturn($isScopeGlobal);
        $eavConfig->shouldReceive('getAttribute')->andReturn($attribute);
    }

    return new WeightTypeNoteText($eavConfig);
}

it('explains why the setting has no scope', function () {
    expect(buildWeightTypeNoteText(true)->getNote())->toContain('default scope only');
});

it('says nothing more when product weight is global, which is the ordinary install', function () {
    expect(buildWeightTypeNoteText(true)->getNote())->not->toContain('Careful');
});

it('warns when product weight is not global', function () {
    expect(buildWeightTypeNoteText(false)->getNote())->toContain('Careful');
});

it('raises no false alarm when the attribute does not exist', function () {
    expect(buildWeightTypeNoteText(null)->getNote())->not->toContain('Careful');
});

it('raises no false alarm, and logs why, when the attribute read fails', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(
        Mockery::type('string'),
        Mockery::on(static fn(array $context): bool => $context['error'] instanceof RuntimeException)
    );

    expect(buildWeightTypeNoteText(null, true)->getNote())->not->toContain('Careful');
});
