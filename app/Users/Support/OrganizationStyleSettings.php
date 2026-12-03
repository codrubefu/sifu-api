<?php

namespace App\Users\Support;

use InvalidArgumentException;

/**
 * Validates the optional per-organization UI theme stored in
 * `organizations.style_settings`. Every key is optional: the SPA keeps its
 * default style for anything missing. Values are restricted to hex colors and
 * a conservative font-family pattern because they are served publicly and
 * applied as CSS custom properties.
 */
final class OrganizationStyleSettings
{
    public const PALETTES = ['primary', 'neutral', 'info', 'accent'];

    public const SHADES = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', '950'];

    public const COLOR_KEYS = ['text', 'heading', 'background'];

    public const SIDEBAR_KEYS = ['background', 'text', 'hover'];

    private const COLOR_PATTERN = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';

    private const FONT_PATTERN = '/^[A-Za-z0-9 ,\'"\-]{1,200}$/';

    /**
     * @param  array<mixed>  $settings
     * @return array<string, mixed> The normalized settings.
     *
     * @throws InvalidArgumentException with a list of all problems found.
     */
    public static function validate(array $settings): array
    {
        $errors = [];
        $normalized = [];

        foreach ($settings as $key => $value) {
            $key = (string) $key;

            if ($key === 'colors') {
                if (! is_array($value) || array_is_list($value) && $value !== []) {
                    $errors[] = 'colors must be an object.';

                    continue;
                }

                foreach ($value as $palette => $shades) {
                    $palette = (string) $palette;

                    if (! in_array($palette, self::PALETTES, true)) {
                        $errors[] = "colors.{$palette} is not a supported palette (".implode(', ', self::PALETTES).').';

                        continue;
                    }

                    if (! is_array($shades)) {
                        $errors[] = "colors.{$palette} must be an object of shades.";

                        continue;
                    }

                    foreach ($shades as $shade => $color) {
                        $shade = (string) $shade;

                        if (! in_array($shade, self::SHADES, true)) {
                            $errors[] = "colors.{$palette}.{$shade} is not a supported shade (".implode(', ', self::SHADES).').';
                        } elseif (! self::isColor($color)) {
                            $errors[] = "colors.{$palette}.{$shade} must be a hex color.";
                        } else {
                            $normalized['colors'][$palette][$shade] = $color;
                        }
                    }
                }
            } elseif (in_array($key, self::COLOR_KEYS, true)) {
                self::isColor($value) ? $normalized[$key] = $value : $errors[] = "{$key} must be a hex color.";
            } elseif ($key === 'sidebar') {
                if (! is_array($value)) {
                    $errors[] = 'sidebar must be an object.';

                    continue;
                }

                foreach ($value as $sidebarKey => $color) {
                    $sidebarKey = (string) $sidebarKey;

                    if (! in_array($sidebarKey, self::SIDEBAR_KEYS, true)) {
                        $errors[] = "sidebar.{$sidebarKey} is not supported (".implode(', ', self::SIDEBAR_KEYS).').';
                    } elseif (! self::isColor($color)) {
                        $errors[] = "sidebar.{$sidebarKey} must be a hex color.";
                    } else {
                        $normalized['sidebar'][$sidebarKey] = $color;
                    }
                }
            } elseif ($key === 'font_family') {
                is_string($value) && preg_match(self::FONT_PATTERN, $value) === 1
                    ? $normalized[$key] = $value
                    : $errors[] = 'font_family may contain only letters, digits, spaces, commas, quotes and hyphens (max 200).';
            } else {
                $errors[] = "{$key} is not a supported setting.";
            }
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(PHP_EOL, $errors));
        }

        return $normalized;
    }

    private static function isColor(mixed $value): bool
    {
        return is_string($value) && preg_match(self::COLOR_PATTERN, $value) === 1;
    }
}
