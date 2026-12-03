<?php

namespace App\Console\Commands;

use App\Users\Services\QwanKiDoClubProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

class AddQwanKiDoClubEvent extends Command
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    protected $signature = 'qwankido:add-event
        {file : The registration CSV used by qwankido:create-clubs}
        {--title= : Event title}
        {--category=Antrenamente : Event category name (created in a club when missing), e.g. Stagii or Antrenamente}
        {--recurrence=once : once or weekly}
        {--date= : Start date (YYYY-MM-DD); the only date for a one-time event}
        {--until= : Last date (YYYY-MM-DD) of a weekly event; empty keeps generating on a rolling window}
        {--days= : Comma-separated weekdays for a weekly event, e.g. tuesday,thursday}
        {--start=18:00 : Start time (HH:MM)}
        {--end=19:30 : End time (HH:MM)}
        {--description= : Event description}
        {--max-participants= : Maximum participants per occurrence}';

    protected $description = 'Add the same event to every Qwan Ki Do club organization listed in the registration CSV.';

    public function handle(QwanKiDoClubProvisioningService $provisioning): int
    {
        $data = [
            'title' => $this->option('title'),
            'category' => $this->option('category'),
            'description' => $this->option('description'),
            'recurrence_type' => $this->option('recurrence'),
            'recurrence_days' => $this->option('days') === null ? null
                : array_values(array_filter(array_map(fn ($day) => strtolower(trim($day)), explode(',', $this->option('days'))))),
            'start_date' => $this->option('date'),
            'end_date' => $this->option('until'),
            'start_time' => $this->option('start'),
            'end_time' => $this->option('end'),
            'max_participants' => $this->option('max-participants'),
        ];

        $validator = Validator::make($data, [
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'recurrence_type' => ['required', Rule::in(['once', 'weekly'])],
            'recurrence_days' => ['nullable', 'required_if:recurrence_type,weekly', 'array', 'min:1'],
            'recurrence_days.*' => [Rule::in(self::DAYS)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'max_participants' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $data['max_participants'] = $data['max_participants'] === null ? null : (int) $data['max_participants'];

        try {
            $clubs = $provisioning->clubsFromCsv($this->argument('file'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;

        foreach ($clubs as $club) {
            $organization = $club['slug'] === '' ? null : $provisioning->findProvisioned($club);

            if ($organization === null) {
                $rows[] = [$club['line'], $club['slug'] ?: '?', $club['organization'], 'skipped (organization not found)'];

                continue;
            }

            try {
                $event = $provisioning->addEvent($organization, $club['email'], $data);
                $rows[] = [$club['line'], $club['slug'], $club['organization'], $event === null
                    ? 'skipped (same title and date already exists)'
                    : "added (event ID {$event->id}, {$event->occurrences()->count()} occurrences)"];
            } catch (Throwable $exception) {
                $failed = true;
                $rows[] = [$club['line'], $club['slug'], $club['organization'], 'error: '.$exception->getMessage()];
            }
        }

        $this->table(['CSV line', 'Slug', 'Organization', 'Result'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
