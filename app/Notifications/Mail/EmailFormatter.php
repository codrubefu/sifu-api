<?php

namespace App\Notifications\Mail;

use Carbon\Carbon;
use Illuminate\Support\HtmlString;
use Throwable;

/** Presentation helpers shared by every outgoing e-mail (dates, plain text → HTML). */
class EmailFormatter
{
    /**
     * Payloads carry machine dates (ISO-8601 / Y-m-d). Render them the way the UI does:
     * "29.11.2026" or "29.11.2026, 18:30". Values already formatted are left untouched.
     */
    public static function formatValues(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value) && ($key === 'date' || str_ends_with((string) $key, '_at'))) {
                $values[$key] = self::date($value);
            }
        }

        return $values;
    }

    public static function date(string $value): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ](\d{2}):(\d{2}))?/', $value, $match)) {
            return $value;
        }

        try {
            // Wall-clock time is stored as-is, so the offset is not applied.
            $date = Carbon::parse(substr($value, 0, 19));
        } catch (Throwable) {
            return $value;
        }

        $hasTime = isset($match[1]) && ($match[1].$match[2]) !== '0000';

        return $date->format($hasTime ? 'd.m.Y, H:i' : 'd.m.Y');
    }

    /** Escapes a plain-text template body, keeps line breaks as paragraphs and links URLs. */
    public static function bodyToHtml(string $body): HtmlString
    {
        $paragraphs = preg_split('/\R{2,}/', trim($body)) ?: [];
        $html = '';
        foreach ($paragraphs as $paragraph) {
            $escaped = nl2br(e(trim($paragraph)), false);
            $linked = preg_replace(
                '~https?://[^\s<]+~',
                '<a href="$0" style="color:#237c68;text-decoration:underline;word-break:break-all;">$0</a>',
                $escaped,
            );
            $html .= '<p style="margin:0 0 16px;">'.$linked.'</p>';
        }

        return new HtmlString($html);
    }
}
