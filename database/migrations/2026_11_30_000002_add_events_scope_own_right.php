<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * events.scope_own limits an instructor to the events they teach. It is not granted
 * automatically: administrators add it to instructor groups (UI preset "Grup Instructor").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('rights')->where('name', 'events.scope_own')->exists()) {
            return;
        }

        DB::table('rights')->insert([
            'name' => 'events.scope_own',
            'label' => 'Only own events',
            'description' => 'Restrict events, occurrences, check-ins and member lists to events where the user is the instructor (ignored with events.manage).',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $rightId = DB::table('rights')->where('name', 'events.scope_own')->value('id');

        DB::table('group_right')->where('right_id', $rightId)->delete();
        DB::table('rights')->where('id', $rightId)->delete();
    }
};
