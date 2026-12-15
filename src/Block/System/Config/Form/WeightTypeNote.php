<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Block\System\Config\Form;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MyParcelNL\Magento\Service\Settings\WeightTypeNoteText;

/**
 * The note model of the weight type setting. Renders no control; the text comes from WeightTypeNoteText.
 */
class WeightTypeNote extends Template implements NoteProviderInterface
{
    private WeightTypeNoteText $noteText;

    public function __construct(Context $context, WeightTypeNoteText $noteText, array $data = [])
    {
        parent::__construct($context, $data);
        $this->noteText = $noteText;
    }

    /** Get the note, with a warning when product weight is not global. */
    public function getNote(): string
    {
        return $this->noteText->getNote();
    }
}
