<?php

namespace Tests\Feature;

use App\Articles\Jobs\TransitionArticlePublicationStatus;
use App\Notifications\Queue\SignalSafeWorker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SignalSafeWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_container_resolves_signal_safe_worker_with_original_dependencies(): void
    {
        $worker = $this->app->make('queue.worker');

        $this->assertInstanceOf(SignalSafeWorker::class, $worker);
        $this->assertSame($this->app['queue'], (fn () => $this->manager)->call($worker));
    }

    public function test_daemon_worker_drains_database_queue_without_async_signals(): void
    {
        // Simulates hosting where pcntl is loaded but pcntl_alarm() is disabled.
        $this->app->instance('queue.worker', new class($this->app['queue'], $this->app['events'], $this->app[ExceptionHandler::class], fn () => false) extends SignalSafeWorker
        {
            protected function supportsAsyncSignals()
            {
                return false;
            }
        });

        dispatch(new TransitionArticlePublicationStatus)->onConnection('database');
        dispatch(new TransitionArticlePublicationStatus)->onConnection('database');
        $this->assertSame(2, DB::table('jobs')->count());

        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 3])
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
