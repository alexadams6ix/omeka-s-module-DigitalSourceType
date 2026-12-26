<?php

namespace DigitalSourceType\Form;

use DigitalSourceType\Describer;
use Laminas\Form\Element\Checkbox;
use Laminas\Form\Form;
use Omeka\Form\Element\PropertySelect;

class ConfigForm extends Form
{
    public const READ_EXISTING = 'read_existing';

    public function init()
    {
        $this->add([
            'name' => Describer::PROPERTY_SETTING,
            'type' => PropertySelect::class,
            'options' => [
                'label' => 'Property', // @translate
                'info' => 'The term is added to this property of the media. A value that is there already stays as it is.', // @translate
                'empty_option' => '',
            ],
            'attributes' => [
                'id' => Describer::PROPERTY_SETTING,
                'class' => 'chosen-select',
                'required' => true,
            ],
        ]);
        $this->add([
            'name' => self::READ_EXISTING,
            'type' => Checkbox::class,
            'options' => [
                'label' => 'Read the pictures that are here already', // @translate
                'info' => 'New pictures are read when they are added. This reads all the others once, as a job in the background.', // @translate
            ],
            'attributes' => [
                'id' => self::READ_EXISTING,
            ],
        ]);
    }
}
