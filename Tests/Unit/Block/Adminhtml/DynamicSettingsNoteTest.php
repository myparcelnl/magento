<?php

declare(strict_types=1);

use Magento\Framework\View\LayoutInterface;
use MyParcelNL\Magento\Block\Adminhtml\DynamicSettings;
use MyParcelNL\Magento\Block\System\Config\Form\NoteProviderInterface;
use MyParcelNL\Magento\Block\System\Config\Form\WeightTypeNote;

it('asks for no note on a field that declares no note model', function () {
    $created  = false;
    $settings = dynamicSettingsCreating(static function () use (&$created) {
        $created = true;
    });

    expect($settings->getNoteFor(['id' => 'paper_type']))->toBe('')
        ->and($created)->toBeFalse();
});

/**
 * DynamicSettings whose layout answers createBlock() with the given callback.
 *
 * A partial mock, because the test bootstrap stubs Magento\Backend\Block\Template empty, so the
 * real getLayout() does not exist here.
 *
 * @return DynamicSettings|Mockery\MockInterface
 */
function dynamicSettingsCreating(callable $createBlock): DynamicSettings
{
    $layout = Mockery::mock(LayoutInterface::class);
    $layout->shouldReceive('createBlock')->andReturnUsing($createBlock);

    $settings = Mockery::mock(DynamicSettings::class)->makePartial();
    $settings->shouldReceive('getLayout')->andReturn($layout);

    return $settings;
}

it('renders the note of the note model, and hands it the field', function () {
    $field = ['id' => 'weight_indication', 'note_model' => WeightTypeNote::class];

    $note = Mockery::mock(Magento\Framework\DataObject::class . ', ' . NoteProviderInterface::class);
    $note->shouldReceive('setData')->once()->with('field', $field);
    $note->shouldReceive('getNote')->andReturn('the computed note');

    $settings = dynamicSettingsCreating(static fn(string $class) => WeightTypeNote::class === $class ? $note : new Magento\Framework\DataObject());

    expect($settings->getNoteFor($field))->toBe('the computed note');
});

it('renders no note, and logs why, when the note model is not a note provider', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()->with(Mockery::pattern('/no note provider/'), ['note_model' => 'Some\\Other\\Block']);

    // It has a working getNote(), so only the NoteProviderInterface check can give ''.
    $block = new class extends Magento\Framework\DataObject {
        public function getNote(): string
        {
            return 'a note from a block that is not a note provider';
        }
    };

    $settings = dynamicSettingsCreating(static fn() => $block);

    expect($settings->getNoteFor(['note_model' => 'Some\\Other\\Block']))->toBe('');
});

it('renders no note, keeps the settings screen up and logs why, when the note model fails', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(
        Mockery::type('string'),
        Mockery::on(static fn(array $context): bool => WeightTypeNote::class === $context['note_model']
            && $context['error'] instanceof RuntimeException)
    );

    $settings = dynamicSettingsCreating(static function () {
        throw new RuntimeException('no such block');
    });

    expect($settings->getNoteFor(['note_model' => WeightTypeNote::class]))->toBe('');
});
