<?php

namespace Concept7\StatamicMailerlite\Commands;

use Illuminate\Console\Command;

class StatamicMailerliteCommand extends Command
{
    public $signature = 'statamicmailerlite';

    public $description = 'My command';

    public function handle(): int
    {
        $this->comment('All done');

        return self::SUCCESS;
    }
}
