<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table): void {
            $table->unsignedInteger('position')->nullable()->index();
            $table->unsignedSmallInteger('min_months_in_previous_grade')->nullable();
            $table->unsignedInteger('min_attendances_since_previous_grade')->nullable();
        });

        // Backfill: per organization, keep the creation order.
        DB::table('grades')->orderBy('organization_id')->orderBy('id')->get(['id', 'organization_id'])
            ->groupBy('organization_id')
            ->each(fn ($grades) => $grades->values()->each(
                fn ($grade, int $index) => DB::table('grades')->where('id', $grade->id)->update(['position' => $index + 1])
            ));
    }

    public function down(): void
    {
        Schema::table('grades', function (Blueprint $table): void {
            $table->dropIndex(['position']);
            $table->dropColumn(['position', 'min_months_in_previous_grade', 'min_attendances_since_previous_grade']);
        });
    }
};
