<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class WhereDateIndexedMacroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('date_macro_rows', function (Blueprint $table): void {
            $table->id();
            $table->date('day')->nullable();
            $table->dateTime('moment')->nullable();
        });

        DB::table('date_macro_rows')->insert([
            ['day' => '2026-11-25', 'moment' => '2026-11-25 23:59:59'],
            ['day' => '2026-11-26', 'moment' => '2026-11-26 00:00:00'],
            ['day' => '2026-11-26', 'moment' => '2026-11-26 13:30:00'],
            ['day' => '2026-11-27', 'moment' => '2026-11-27 00:00:00'],
            ['day' => null, 'moment' => null],
        ]);
    }

    public function test_matches_where_date_for_every_operator_on_date_and_datetime_columns(): void
    {
        foreach (['day', 'moment'] as $column) {
            foreach (['=', '>=', '>', '<', '<='] as $operator) {
                foreach (['2026-11-26', Carbon::parse('2026-11-26 18:45:00')] as $value) {
                    $expected = DB::table('date_macro_rows')->whereDate($column, $operator, $value)->orderBy('id')->pluck('id')->all();
                    $actual = DB::table('date_macro_rows')->whereDateIndexed($column, $operator, $value)->orderBy('id')->pluck('id')->all();

                    $this->assertSame($expected, $actual, "{$column} {$operator}");
                }
            }
        }
    }

    public function test_two_argument_form_means_equal_and_sql_does_not_wrap_the_column(): void
    {
        $query = DB::table('date_macro_rows')->whereDateIndexed('moment', '2026-11-26');

        $this->assertSame([2, 3], $query->orderBy('id')->pluck('id')->all());
        $this->assertStringNotContainsStringIgnoringCase('date(', $query->toSql());
        $this->assertStringNotContainsStringIgnoringCase('strftime', $query->toSql());
    }

    public function test_rejects_unsupported_operators(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DB::table('date_macro_rows')->whereDateIndexed('day', '!=', '2026-11-26');
    }
}
