<?php

namespace Concept7\StatamicMailerLite\Http\Controllers\CP;

use Concept7\StatamicMailerLite\Stache\FormConfigRepository;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Statamic\CP\Column;
use Statamic\CP\PublishForm;
use Statamic\Exceptions\FormNotFoundException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Form;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Support\Str;

class FormConfigController extends CpController
{
    public function __construct(
        Request $request,
        private FormConfigRepository $repository,
    ) {
        parent::__construct($request);
    }

    public function index()
    {
        $columns = [
            Column::make('title')->label(__('Form')),
            Column::make('enabled')->label(__('Enabled')),
            Column::make('subscriber_groups')->label(__('Subscriber Groups')),
        ];

        $configs = $this->repository->all()->map(function ($config) {
            $form = Form::find($config->form());

            return [
                'id' => $config->id(),
                'title' => $form ? __($form->title()) : $config->form(),
                'enabled' => $config->enabled(),
                'subscriber_groups' => count($config->subscriberGroups()) ?: '—',
                'edit_url' => cp_route('statamic-mailerlite.form-config.edit', $config->id()),
                'delete_url' => cp_route('statamic-mailerlite.form-config.destroy', $config->id()),
            ];
        })->values();

        return Inertia::render('statamic-mailerlite::FormConfig/Index', [
            'configs' => $configs,
            'initialColumns' => $columns,
            'title' => __('MailerLite'),
            'createUrl' => cp_route('statamic-mailerlite.form-config.create'),
        ]);
    }

    public function create()
    {
        return PublishForm::make($this->formBlueprint())
            ->title(__('Create Form Config'))
            ->values([
                'form_handle' => '',
                'enabled' => false,
                'subscriber_groups' => [],
                'field_mapping' => [],
            ])
            ->asConfig()
            ->submittingTo(cp_route('statamic-mailerlite.form-config.store'), 'POST');
    }

    public function store(Request $request)
    {
        $publishForm = PublishForm::make($this->formBlueprint());
        $values = $publishForm->submit($request->all());

        $formHandle = $values['form_handle'];

        $this->findFormOrFail($formHandle);

        if ($this->repository->findByForm($formHandle)) {
            abort(422, __('A config for this form already exists.'));
        }

        $id = Str::uuid()->toString();

        $config = $this->repository->make();
        $config
            ->id($id)
            ->form($formHandle)
            ->enabled($values['enabled'])
            ->subscriberGroups($values['subscriber_groups'] ?: null)
            ->fieldMapping($values['field_mapping'] ?? []);

        $this->repository->save($config);

        session()->flash('success', __('Form config created'));

        return ['redirect' => cp_route('statamic-mailerlite.form-config.edit', $id)];
    }

    public function edit(string $id)
    {
        $config = $this->repository->find($id);

        if (! $config) {
            abort(404, __('Form config not found.'));
        }

        $form = $this->findFormOrFail($config->form());

        $values = [
            'enabled' => $config->enabled(),
            'subscriber_groups' => $config->subscriberGroups(),
            'field_mapping' => $config->fieldMapping(),
        ];

        return PublishForm::make($this->formBlueprint($config->form()))
            ->title(__('MailerLite — :form', ['form' => $form->title()]))
            ->values($values)
            ->asConfig()
            ->submittingTo(cp_route('statamic-mailerlite.form-config.update', $id));
    }

    public function update(string $id, Request $request)
    {
        $config = $this->repository->find($id);

        if (! $config) {
            abort(404, __('Form config not found.'));
        }

        $this->findFormOrFail($config->form());

        $publishForm = PublishForm::make($this->formBlueprint($config->form()));
        $values = $publishForm->submit($request->all());

        $config
            ->enabled($values['enabled'])
            ->subscriberGroups($values['subscriber_groups'] ?: null)
            ->fieldMapping($values['field_mapping'] ?? []);

        $this->repository->save($config);

        $this->success(__('Saved'));
    }

    public function destroy(string $id)
    {
        $config = $this->repository->find($id);

        if (! $config) {
            abort(404, __('Form config not found.'));
        }

        $this->repository->delete($config);

        return [
            'message' => __('Form config deleted'),
            'redirect' => cp_route('statamic-mailerlite.form-config.index'),
        ];
    }

    private function findFormOrFail(string $handle): \Statamic\Contracts\Forms\Form
    {
        try {
            return Form::findOrFail($handle);
        } catch (FormNotFoundException) {
            abort(404, "Form [{$handle}] not found.");
        }
    }

    private function formBlueprint(?string $formHandle = null): \Statamic\Fields\Blueprint
    {
        $sections = [];

        if (! $formHandle) {
            $configuredForms = $this->repository->all()
                ->map(fn ($config) => $config->form())
                ->all();

            $availableForms = Form::all()
                ->reject(fn ($form) => in_array($form->handle(), $configuredForms))
                ->mapWithKeys(fn ($form) => [$form->handle() => __($form->title())])
                ->all();

            $sections[] = [
                'display' => __('Form'),
                'fields' => [
                    [
                        'handle' => 'form_handle',
                        'field' => [
                            'type' => 'select',
                            'display' => __('Statamic Form'),
                            'instructions' => __('Select the form to configure for MailerLite.'),
                            'options' => $availableForms,
                            'validate' => 'required',
                        ],
                    ],
                ],
            ];
        }

        $sections[] = [
            'display' => __('General'),
            'fields' => [
                [
                    'handle' => 'enabled',
                    'field' => [
                        'type' => 'toggle',
                        'display' => __('Enabled'),
                        'instructions' => __('Enable MailerLite integration for this form.'),
                    ],
                ],
                [
                    'handle' => 'subscriber_groups',
                    'field' => [
                        'type' => 'mailer_lite_groups',
                        'display' => __('Subscriber Groups'),
                        'instructions' => __('Select the MailerLite subscriber groups to add subscribers to.'),
                    ],
                ],
            ],
        ];

        $sections[] = [
            'display' => __('Field Mapping'),
            'fields' => [
                [
                    'handle' => 'field_mapping',
                    'field' => [
                        'type' => 'grid',
                        'display' => __('Field Mapping'),
                        'instructions' => __('Map form fields to MailerLite subscriber fields.'),
                        'add_row' => __('Add Mapping'),
                        'fields' => [
                            [
                                'handle' => 'form_field',
                                'field' => [
                                    'type' => 'text',
                                    'display' => __('Form Field'),
                                ],
                            ],
                            [
                                'handle' => 'mailerlite_field',
                                'field' => [
                                    'type' => 'text',
                                    'display' => __('MailerLite Field'),
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return Blueprint::make()->setContents([
            'tabs' => [
                'main' => [
                    'sections' => $sections,
                ],
            ],
        ]);
    }
}
