<?php

namespace App\Events\Http\Middleware;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Events\Support\InstructorScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects (403) requests from scoped instructors that target an event or
 * occurrence they do not teach: the {event}/{occurrence} route parameters and
 * the occurrence_id input used by the check-in endpoints.
 */
class EnforceInstructorScope
{
    public function __construct(private readonly InstructorScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $this->scope->restricts($user)) {
            return $next($request);
        }

        $event = $request->route('event');
        if ($event !== null) {
            $event = $event instanceof Event ? $event : Event::query()->find($event);
            abort_if($event && ! $this->scope->allowsEvent($user, $event), 403, 'This event belongs to another instructor.');
        }

        $occurrence = $request->route('occurrence') ?? ($request->filled('occurrence_id') ? $request->integer('occurrence_id') : null);
        if ($occurrence !== null) {
            $occurrence = $occurrence instanceof EventOccurrence ? $occurrence : EventOccurrence::query()->find($occurrence);
            abort_if($occurrence && ! $this->scope->allowsOccurrence($user, $occurrence), 403, 'This occurrence belongs to another instructor.');
        }

        return $next($request);
    }
}
