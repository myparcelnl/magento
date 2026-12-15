<?php

declare(strict_types=1);

use Magento\Eav\Setup\EavSetup;
use MyParcelNL\Magento\Setup\Migrations\RenamePriorityDeliveryAttribute;

const OLD_PRIORITY_LABEL = '24 hour priority';
const OLD_PRIORITY_NOTE  = 'When enabled, the 24 hour priority checkbox will be shown in the checkout when this product is in the cart, even when the general priority delivery setting is off.';

/**
 * Run the migration on an attribute that stores these texts.
 *
 * @param array{frontend_label: string|false, note: string|false} $stored
 * @return array<string, string> the field => text that the migration wrote
 */
function renamePriorityDeliveryWith(array $stored): array
{
    $written  = [];
    $eavSetup = Mockery::mock(EavSetup::class);
    $eavSetup->shouldReceive('getAttribute')
        ->andReturnUsing(static fn ($entity, $code, string $field) => $stored[$field]);
    $eavSetup->shouldReceive('updateAttribute')
        ->andReturnUsing(static function ($entity, $code, string $field, string $value) use (&$written, $eavSetup) {
            $written[$field] = $value;

            return $eavSetup;
        });

    (new RenamePriorityDeliveryAttribute())->run($eavSetup);

    return $written;
}

it('renames the label and the note while they are the old defaults', function () {
    expect(renamePriorityDeliveryWith(['frontend_label' => OLD_PRIORITY_LABEL, 'note' => OLD_PRIORITY_NOTE]))->toBe([
        'frontend_label' => 'Priority delivery',
        'note'           => RenamePriorityDeliveryAttribute::NOTE,
    ]);
});

it('keeps a label the merchant changed', function () {
    expect(renamePriorityDeliveryWith(['frontend_label' => 'Express', 'note' => OLD_PRIORITY_NOTE]))
        ->toBe(['note' => RenamePriorityDeliveryAttribute::NOTE]);
});

it('changes nothing on a second run', function () {
    expect(renamePriorityDeliveryWith([
        'frontend_label' => RenamePriorityDeliveryAttribute::LABEL,
        'note'           => RenamePriorityDeliveryAttribute::NOTE,
    ]))->toBe([]);
});

it('changes nothing when the attribute does not exist', function () {
    expect(renamePriorityDeliveryWith(['frontend_label' => false, 'note' => false]))->toBe([]);
});
