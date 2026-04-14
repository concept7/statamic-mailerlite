<?php

namespace Concept7\StatamicMailerLite\Stache;

use Statamic\Contracts\Entries\Entry;
use Statamic\Entries\EntryCollection;
use Statamic\Stache\Repositories\EntryRepository;
use Statamic\Stache\Stache;

class FormConfigRepository extends EntryRepository
{
    public function __construct(Stache $stache)
    {
        $this->stache = $stache;
        $this->store = $stache->store('mailerlite-form-configs');
    }

    public function all(): EntryCollection
    {
        return EntryCollection::make(
            $this->store->getItems($this->store->paths()->keys()->all())
        );
    }

    /** @param string $id */
    public function find($id): ?FormConfigEntry
    {
        return $this->store->getItem($id);
    }

    public function findByForm(string $formHandle): ?FormConfigEntry
    {
        return $this->all()->first(fn (FormConfigEntry $config) => $config->form() === $formHandle);
    }

    public function make(): FormConfigEntry
    {
        return new FormConfigEntry;
    }

    public function save($entry): void
    {
        $this->store->save($entry);
    }

    public function delete($entry): void
    {
        $this->store->delete($entry);
    }

    /** @return array<class-string, class-string> */
    public static function bindings(): array
    {
        return [
            Entry::class => FormConfigEntry::class,
        ];
    }
}
