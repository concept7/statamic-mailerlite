<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 4 — composite index for the dashboard 24h failure aggregate query
     * and the activity log ORDER BY query.
     *
     * Source: 04-RESEARCH.md §Existing Index Audit (lines 480-505).
     *
     * The dashboard's `WHERE form_handle = ? AND status IN (?, ?) AND created_at >= ?`
     * GROUP BY query and the activity log's `WHERE form_handle = ? ORDER BY created_at DESC`
     * query both benefit from the leftmost-prefix coverage of (form_handle, status, created_at).
     *
     * Existing single-column indexes on tenant_id, form_handle, created_at are preserved —
     * this migration is purely additive.
     */
    public function up(): void
    {
        Schema::table('mailerlite_activity_log', function (Blueprint $table): void {
            $table->index(
                ['form_handle', 'status', 'created_at'],
                'mailerlite_log_form_status_created_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('mailerlite_activity_log', function (Blueprint $table): void {
            $table->dropIndex('mailerlite_log_form_status_created_idx');
        });
    }
};
