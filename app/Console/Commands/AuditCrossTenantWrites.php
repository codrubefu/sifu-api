<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Incident review for SEC-001 (cross-tenant access through route-model binding):
 * lists audit-log entries where the acting user belongs to another organization than
 * the changed record. Read-only. Reads (GET) are not audited; review web-server
 * access logs separately for those.
 */
class AuditCrossTenantWrites extends Command
{
    protected $signature = 'security:cross-tenant-writes
        {--since= : Only entries created on or after this date (YYYY-MM-DD)}
        {--limit=500 : Maximum number of entries to print}';

    protected $description = 'List audit-log writes whose actor organization differs from the record organization (SEC-001 incident review)';

    public function handle(): int
    {
        $query = DB::table('audit_logs')
            ->join('users as actors', 'actors.id', '=', 'audit_logs.changed_by')
            ->whereNotNull('audit_logs.organization_id')
            ->whereNotNull('actors.organization_id')
            ->whereColumn('audit_logs.organization_id', '!=', 'actors.organization_id');

        if ($this->option('since')) {
            $query->where('audit_logs.created_at', '>=', Carbon::parse((string) $this->option('since'))->startOfDay());
        }

        $total = (clone $query)->count();

        $summary = (clone $query)
            ->selectRaw('actors.organization_id as actor_organization_id, audit_logs.organization_id as record_organization_id, count(*) as total')
            ->groupBy('actors.organization_id', 'audit_logs.organization_id')
            ->orderByDesc('total')
            ->get();

        if ($total === 0) {
            $this->info('No cross-tenant writes found in audit_logs.');

            return self::SUCCESS;
        }

        $this->warn("{$total} cross-tenant audit entries found.");
        $this->table(
            ['Actor organization', 'Record organization (affected)', 'Entries'],
            $summary->map(fn ($row) => [$row->actor_organization_id, $row->record_organization_id, $row->total])->all(),
        );

        $entries = $query
            ->orderBy('audit_logs.created_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get([
                'audit_logs.id', 'audit_logs.created_at', 'audit_logs.event_type', 'audit_logs.model_type',
                'audit_logs.model_id', 'audit_logs.organization_id', 'audit_logs.changed_by', 'actors.organization_id as actor_organization_id',
            ]);

        $this->table(
            ['Log ID', 'At', 'Event', 'Model', 'Model ID', 'Record org', 'Actor', 'Actor org'],
            $entries->map(fn ($row) => [
                $row->id, $row->created_at, $row->event_type, class_basename($row->model_type),
                $row->model_id, $row->organization_id, $row->changed_by, $row->actor_organization_id,
            ])->all(),
        );

        // Non-zero exit lets the command gate an automated check.
        return self::FAILURE;
    }
}
