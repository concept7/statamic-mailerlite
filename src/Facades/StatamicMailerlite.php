<?php

namespace Concept7\StatamicMailerlite\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \Concept7\StatamicMailerlite\StatamicMailerlite
 */
class StatamicMailerlite extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Concept7\StatamicMailerlite\StatamicMailerlite::class;
    }
}
