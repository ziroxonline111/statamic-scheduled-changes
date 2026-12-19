<?php

namespace KareliaLabs\ScheduledChanges\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use KareliaLabs\ScheduledChanges\Applier;
use KareliaLabs\ScheduledChanges\Changes;
use Throwable;

/**
 * The fallback for when Laravel's scheduler is not running: the first request
 * after a change is due applies it before the page is made, so the visitor
 * already sees it. Until something is due this only reads one cache key.
 */
class ApplyDueChanges
{
    public function handle(Request $request, Closure $next)
    {
        try {
            if (($due = Changes::next()) && $due->lte(Carbon::now())) {
                Applier::applyDue();
            }
        } catch (Throwable $e) {
            // A change that cannot be applied never stops the page. The scheduler retries it.
            report($e);
        }

        return $next($request);
    }
}
