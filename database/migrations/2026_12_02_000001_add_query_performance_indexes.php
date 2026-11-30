<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes for the hottest read paths (lists, dashboard, reports,
 * location access scope). Additive only: existing indexes are kept.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<string, array<int, string>>>
     */
    private array $indexes = [
        // Dashboard / financial report: organization + status + paid_at range.
        'payments' => [
            'payments_org_status_paid_at_index' => ['organization_id', 'status', 'paid_at'],
            // Payments of a payable (service_user / event_occurrence_user).
            'payments_model_type_model_id_index' => ['model_type', 'model_id'],
        ],
        // Dashboard activity and audit lists filtered by date range.
        'audit_logs' => [
            'audit_logs_org_created_at_index' => ['organization_id', 'created_at'],
        ],
        // Calendar / occurrence lists filtered by organization and date range.
        'event_occurrences' => [
            'event_occurrences_org_date_index' => ['organization_id', 'occurrence_date'],
        ],
        // Default member list ordering (last_name, first_name) inside an organization.
        'users' => [
            'users_org_last_first_name_index' => ['organization_id', 'last_name', 'first_name'],
        ],
        // LocationAccessScope correlated subqueries and groups/rights checks
        // run on every user query: make them index-only lookups.
        'location_user' => [
            'location_user_user_location_index' => ['user_id', 'location_id'],
        ],
        'group_user' => [
            'group_user_user_group_index' => ['user_id', 'group_id'],
        ],
        // Expiry jobs, dashboard flags and expiration reports.
        'service_user' => [
            'service_user_status_expires_at_index' => ['status', 'expires_at'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
