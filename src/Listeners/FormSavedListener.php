<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Statamic\Events\FormSaved;

final class FormSavedListener
{
    public function __construct(
        private readonly StorageDriverInterface $driver,
    ) {}

    /**
     * Mirror the form-edit screen's MailerLite section into addon storage.
     *
     * Whitelist mass-assignment: read only `enabled`, `mappings`, `groups`.
     *
     * See documentation.md § Phase 3 D-19 + D-20 + FORM-04 + FORM-05
     * + § Threats T-MASS-ASSIGNMENT.
     */
    public function handle(FormSaved $event): void
    {
        $enabled = $event->form->get('enabled');

        // Strict comparison — only literal bool true persists.
        if ($enabled !== true) {
            return;
        }

        $mappings = $event->form->get('mappings');
        $groups = $event->form->get('groups');

        // Phase 1 storage uses `fields`; the form section's handle is `mappings`. Rekey here.
        $payload = [
            'enabled' => true,
            'fields' => is_array($mappings) ? array_values($mappings) : [],
            'groups' => is_array($groups) ? array_values($groups) : [],
        ];

        $this->driver->saveFormConfig($event->form->handle(), $payload);
    }
}
