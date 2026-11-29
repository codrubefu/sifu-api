<?php

namespace App\Users\Support;

use Illuminate\Http\Request;

/**
 * Bounded `per_page` for list endpoints: prevents memory exhaustion and bulk
 * export of personal data through a single huge page.
 */
class Pagination
{
    public const MAX_PER_PAGE = 100;

    public static function perPage(?Request $request = null, int $default = 15, int $max = self::MAX_PER_PAGE): int
    {
        $request ??= request();

        return min(max($request->integer('per_page', $default), 1), $max);
    }
}
