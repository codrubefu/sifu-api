<?php

namespace App\Notifications\Queue;

use Illuminate\Queue\Worker;

/**
 * Queue worker that only uses async signals when the pcntl functions are callable.
 *
 * Shared hosting (Hostico / CloudLinux) loads the pcntl extension but lists pcntl_alarm
 * etc. in disable_functions. Laravel checks only extension_loaded('pcntl'), so the daemon
 * worker reserved a job and then died on "Call to undefined function pcntl_alarm()",
 * leaving the job reserved until retry_after and finally MaxAttemptsExceeded.
 * Without signals --timeout cannot kill a frozen job; MAIL_TIMEOUT and --max-time still apply.
 */
class SignalSafeWorker extends Worker
{
    public static function from(Worker $worker): self
    {
        $instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();

        foreach (get_object_vars($worker) as $property => $value) {
            $instance->{$property} = $value;
        }

        return $instance;
    }

    public static function signalsAvailable(): bool
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_alarm');
    }

    protected function supportsAsyncSignals()
    {
        return self::signalsAvailable();
    }
}
