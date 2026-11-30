<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Training groups ("grupe": Începători, Adulți, Avansați...) per organization, separate from
 * permission groups. An event can address several training groups (`event_training_group`).
 *
 * Replaces the single `events.group_id` (permission group used as an audience): every event that
 * had one gets a training group with the same name in the event's organization, holding a copy of
 * that permission group's members from that organization. A global permission group (no
 * organization, e.g. `admin`) becomes one training group per organization that used it: training
 * groups are always organization-owned, otherwise members/events could not be assigned to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Read legacy data first: on SQLite, dropping a column rebuilds `events`, which would
        // cascade-delete rows already inserted into tables that reference it.
        $hasLegacyColumn = Schema::hasColumn('events', 'group_id');
        $legacyEvents = $hasLegacyColumn
            ? DB::table('events')
                ->join('groups', 'groups.id', '=', 'events.group_id')
                ->orderBy('events.id')
                ->get(['events.id as event_id', 'events.organization_id as event_organization_id', 'groups.id as group_id', 'groups.name', 'groups.organization_id'])
            : collect();
        $legacyMembers = $legacyEvents->isEmpty()
            ? collect()
            : DB::table('group_user')
                ->join('users', 'users.id', '=', 'group_user.user_id')
                ->whereIn('group_user.group_id', $legacyEvents->pluck('group_id')->unique())
                ->get(['group_user.group_id', 'group_user.user_id', 'users.organization_id'])
                ->groupBy('group_id');

        if ($hasLegacyColumn) {
            $this->dropGroupColumn();
        }

        Schema::create('training_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('color', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('training_group_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_group_id')->constrained('training_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['training_group_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('event_training_group', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('training_group_id')->constrained('training_groups')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['event_id', 'training_group_id']);
            $table->index('training_group_id');
        });

        $now = now();
        $trainingGroupIds = [];
        foreach ($legacyEvents as $row) {
            $organizationId = $row->organization_id ?? $row->event_organization_id;
            $key = $row->group_id.':'.($organizationId ?? '');
            if (! isset($trainingGroupIds[$key])) {
                $trainingGroupIds[$key] = DB::table('training_groups')->insertGetId([
                    'organization_id' => $organizationId,
                    'name' => $this->uniqueName($organizationId, $row->name),
                    'is_active' => true,
                    'sort_order' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $members = ($legacyMembers->get($row->group_id) ?? collect())
                    ->filter(fn (object $member): bool => $organizationId === null || (int) $member->organization_id === (int) $organizationId)
                    ->unique('user_id');
                $members->chunk(500)->each(fn ($chunk) => DB::table('training_group_user')->insert($chunk->map(fn (object $member): array => [
                    'training_group_id' => $trainingGroupIds[$key],
                    'user_id' => $member->user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all()));
            }

            DB::table('event_training_group')->insert([
                'event_id' => $row->event_id,
                'training_group_id' => $trainingGroupIds[$key],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Lossy: training groups have no permission-group counterpart, so `events.group_id` comes back empty.
        Schema::dropIfExists('event_training_group');
        Schema::dropIfExists('training_group_user');
        Schema::dropIfExists('training_groups');

        if (! Schema::hasColumn('events', 'group_id')) {
            Schema::table('events', function (Blueprint $table): void {
                $table->foreignId('group_id')->nullable()->after('instructor_id')->constrained()->nullOnDelete();
            });
        }
    }

    // `name` is unique per organization: an organization group and a global group may share a name.
    private function uniqueName(?int $organizationId, string $name): string
    {
        $candidate = $name;
        for ($suffix = 2; DB::table('training_groups')->where('organization_id', $organizationId)->where('name', $candidate)->exists(); $suffix++) {
            $candidate = "{$name} ({$suffix})";
        }

        return $candidate;
    }

    private function dropGroupColumn(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('events'))
            ->filter(fn (array $foreignKey): bool => $foreignKey['columns'] === ['group_id']);

        if ($foreignKeys->isNotEmpty()) {
            Schema::table('events', function (Blueprint $table) use ($foreignKeys): void {
                if (Schema::getConnection()->getDriverName() === 'sqlite') {
                    $table->dropForeign(['group_id']);

                    return;
                }

                foreach ($foreignKeys->pluck('name')->filter() as $name) {
                    $table->dropForeign($name);
                }
            });
        }

        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('group_id');
        });
    }
};
