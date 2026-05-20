<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Storage;

enum StorageMode: string
{
    case Yaml = 'yaml';
    case SpatieFile = 'spatie-file';
    case SpatieDatabase = 'spatie-db';
}
