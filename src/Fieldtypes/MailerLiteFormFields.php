<?php

namespace Concept7\StatamicMailerLite\Fieldtypes;

use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;

class MailerLiteFormFields extends Fieldtype
{
    protected $selectable = false;

    /**
     * The form is resolved from the current CP route because this fieldtype is
     * registered through a wildcard Form::appendConfigFields() call, which has
     * no form context of its own.
     *
     * @return array{options: array<int, array{label: string, value: string}>}
     */
    public function preload(): array
    {
        return [
            'options' => $this->formFieldOptions(),
        ];
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function formFieldOptions(): array
    {
        $form = request()->route('form');

        if (is_string($form)) {
            $form = Form::find($form);
        }

        if (! $form instanceof FormContract) {
            return [];
        }

        return $form->blueprint()->fields()->all()
            ->map(fn (Field $field): array => [
                'label' => $field->display(),
                'value' => $field->handle(),
            ])
            ->values()
            ->all();
    }
}
