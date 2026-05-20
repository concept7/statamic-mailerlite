<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Landlord tenants table — mirrors Spatie's create_landlord_tenants_table.php.stub
 * verbatim so MultitenantTestCase can load it via loadMigrationsFrom() without
 * needing to resolve the .php.stub extension (Laravel's migrator only globs *.php).
 *
 * Source: vendor/spatie/laravel-multitenancy/database/migrations/landlord/create_landlord_tenants_table.php.stub
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('domain')->unique();
            $table->string('database')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
