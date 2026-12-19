<?php

namespace KareliaLabs\ScheduledChanges\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use KareliaLabs\ScheduledChanges\Change;
use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\Console\ApplyCommand;
use KareliaLabs\ScheduledChanges\Presenter;
use KareliaLabs\ScheduledChanges\Scheduling;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Content > Scheduled Changes: every upcoming change to an entry the person
 * may see. Moving or cancelling one needs the right to schedule it.
 */
class ScheduledChangesController extends CpController
{
    /** The scheduler counts as running when it ran within this many minutes. */
    public const SCHEDULER_GRACE = 5;

    public function index()
    {
        return Inertia::render('statamic-scheduled-changes::Index', array_merge($this->state(), [
            'listUrl' => cp_route('karelia-scheduled-changes.list'),
            'baseUrl' => cp_route('karelia-scheduled-changes.index'),
            // The line for the server's crontab. The site's folder is not sent to the browser.
            'cron' => '* * * * * cd /path-to-your-site && php artisan schedule:run >> /dev/null 2>&1',
        ]));
    }

    public function list()
    {
        return $this->state();
    }

    public function update(Request $request, string $change)
    {
        [$change, $entry] = $this->find($change);
        $user = User::current();

        if (! Scheduling::canSchedule($user, $entry)) {
            throw new AuthorizationException($entry->revisionsEnabled()
                ? __('Moving this change needs permission to edit and to publish this entry.')
                : __('Moving this change needs permission to edit this entry.'));
        }

        try {
            $time = Carbon::parse((string) $request->input('when'), 'UTC')->utc()->startOfMinute();
        } catch (Throwable) {
            throw ValidationException::withMessages(['when' => __('Choose a date and a time.')]);
        }

        if (! $request->filled('when') || $time->lte(Carbon::now())) {
            throw ValidationException::withMessages(['when' => __('Choose a time in the future.')]);
        }

        $change->when = $time;
        $change->error = null;

        // When the person who scheduled it may no longer make it, the change becomes yours,
        // and goes live with your permissions.
        if (! Scheduling::canSchedule($change->user ? User::find($change->user) : null, $entry)) {
            $change->user = $user->id();
        }

        Changes::save($change);

        return $this->state();
    }

    public function destroy(string $change)
    {
        [$change, $entry] = $this->find($change);

        if (! Scheduling::canCancel(User::current(), $entry)) {
            throw new AuthorizationException($entry->revisionsEnabled()
                ? __('Cancelling this change needs permission to edit and to publish this entry.')
                : __('Cancelling this change needs permission to edit this entry.'));
        }

        Changes::delete($change->id);

        return $this->state();
    }

    private function state(): array
    {
        $user = User::current();
        $lastRun = Cache::get(ApplyCommand::HEARTBEAT);

        $rows = Changes::all()
            ->map(fn (Change $change) => [$change, Entry::find($change->entry)])
            ->filter(fn ($pair) => $pair[1] && Scheduling::canSee($user, $pair[1]))
            ->map(fn ($pair) => Presenter::row($pair[1], $pair[0], $user))
            ->values();

        return [
            'changes' => $rows->all(),
            'multisite' => \Statamic\Facades\Site::hasMultiple(),
            'scheduler' => [
                'lastRun' => $lastRun ? Carbon::createFromTimestamp($lastRun, 'UTC')->toIso8601String() : null,
                'running' => $lastRun && Carbon::createFromTimestamp($lastRun, 'UTC')->gt(Carbon::now()->subMinutes(self::SCHEDULER_GRACE)),
            ],
        ];
    }

    /** A change the person may not see is treated as one that does not exist. */
    private function find(string $id): array
    {
        $change = Changes::find($id);
        $entry = $change ? Entry::find($change->entry) : null;

        if (! $change || ! $entry || ! Scheduling::canSee(User::current(), $entry)) {
            throw new NotFoundHttpException(__('This scheduled change no longer exists.'));
        }

        return [$change, $entry];
    }
}
