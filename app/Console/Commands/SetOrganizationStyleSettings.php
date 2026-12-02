<?php

namespace App\Console\Commands;

use App\Users\Models\Organization;
use App\Users\Support\OrganizationStyleSettings;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;

/**
 * Platform-operator tool: loads an organization's optional UI theme from a
 * JSON file into `organizations.style_settings`, clears it (back to the SPA's
 * default style) or, without options, prints the current value.
 */
class SetOrganizationStyleSettings extends Command
{
    protected $signature = 'organization:style-settings {organization : Organization ID}
        {--file= : Path to a JSON file with the style settings}
        {--clear : Remove custom styles; the UI falls back to the default style}';

    protected $description = 'Set, clear or show the optional UI style settings (JSON) of one organization.';

    public function handle(): int
    {
        $id = $this->argument('organization');
        $organization = ctype_digit((string) $id) ? Organization::find((int) $id) : null;

        if (! $organization) {
            $this->error('Invalid organization.');

            return self::FAILURE;
        }

        $file = $this->option('file');

        if ($file !== null && $this->option('clear')) {
            $this->error('Use either --file or --clear.');

            return self::FAILURE;
        }

        if ($this->option('clear')) {
            $organization->style_settings = null;
            $organization->save();
        } elseif ($file !== null) {
            if (! is_file($file) || ! is_readable($file)) {
                $this->error("File not readable: {$file}");

                return self::FAILURE;
            }

            try {
                $decoded = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $this->error('Invalid JSON: '.$exception->getMessage());

                return self::FAILURE;
            }

            if (! is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
                $this->error('The JSON root must be an object.');

                return self::FAILURE;
            }

            try {
                $settings = OrganizationStyleSettings::validate($decoded);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $organization->style_settings = $settings === [] ? null : $settings;
            $organization->save();
        }

        $this->info(sprintf(
            'Organization %d: style_settings = %s',
            $organization->id,
            $organization->style_settings === null
                ? 'null (default style)'
                : json_encode($organization->style_settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ));

        return self::SUCCESS;
    }
}
