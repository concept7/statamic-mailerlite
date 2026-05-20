<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailerlite_activity_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable()->index();
            $table->string('form_handle')->index();
            $table->string('submission_id')->nullable();
            $table->string('status'); // enum-cast at model layer (D-17): success | transient_failure | permanent_failure
            $table->json('payload');
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->index();
            // D-17 — NO updated_at. Append-only log.
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailerlite_activity_log');
    }
};
