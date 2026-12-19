<?php

namespace KareliaLabs\ScheduledChanges\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KareliaLabs\ScheduledChanges\Capture;
use KareliaLabs\ScheduledChanges\Change;
use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\ScheduleFieldtype;
use KareliaLabs\ScheduledChanges\Scheduling;
use KareliaLabs\ScheduledChanges\State;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Http\Resources\CP\Entries\Entry as EntryResource;
use Throwable;

/**
 * A save of a published entry with a time in "Schedule changes" goes through
 * Statamic's own entry controller as usual, so it is validated and processed
 * the same way. Just before Statamic would write the entry, the change is
 * kept as a scheduled change instead, and the live entry stays as it is.
 */
class ScheduleOnSave
{
    public const ROUTE = 'statamic.cp.collections.entries.update';

    public function handle(Request $request, Closure $next)
    {
        $when = $request->input(ScheduleFieldtype::FIELD);

        if (blank($when) || $request->route()?->getName() !== self::ROUTE) {
            return $next($request);
        }

        $entry = $request->route('entry');
        $entry = $entry instanceof EntryContract ? $entry : Entry::find($entry);

        if (! $entry) {
            return $next($request);
        }

        $user = User::current();

        if (! Scheduling::canSchedule($user, $entry)) {
            throw new AuthorizationException($entry->revisionsEnabled()
                ? __('Scheduling a change needs permission to edit and to publish this entry.')
                : __('Scheduling a change needs permission to edit this entry.'));
        }

        if (! $entry->published()) {
            $this->refuse(__('Only published entries can have scheduled changes. Save a draft as usual.'));
        }

        $time = $this->time($when);
        $before = State::ofEntry($entry);

        // The live entry as the form shows it. With revisions on, the form shows the working
        // copy, so its edits count as changed too: the change holds the form as it was saved.
        $shown = $this->formValues($request, $entry);

        Capture::begin($entry->id(), $before);

        try {
            $response = $next($request);
        } finally {
            if ($after = Capture::end()) {
                // Statamic's controller changed the entry in memory before it was stopped.
                $this->restore($entry, $before);
            }
        }

        if ($after === null) {
            if ($response instanceof JsonResponse && $response->getStatusCode() === 200 && ($response->getData(true)['saved'] ?? false)) {
                Log::warning("Karelia Scheduled Changes: entry {$entry->id()} was saved with a time but not scheduled.");
            }

            // Statamic refused the save, for example because a field is invalid.
            return $response;
        }

        $touched = fn (string $key) => $this->touched($request, $shown, $before, $entry, $key);

        if ($request->has('parent') && $touched('parent')) {
            $this->refuse(__('Moving an entry to another parent cannot be scheduled. Save the move on its own.'));
        }

        [$changes, $was] = State::diff($before, $after);

        // Only what the editor changed in the form. A field Statamic would fill in on any save,
        // such as a default value, is not part of the change, so it never undoes a later edit.
        foreach (array_keys($changes['data'] ?? []) as $key) {
            if ($key === 'parent' || ! $touched($key)) {
                unset($changes['data'][$key], $was['data'][$key]);
            }
        }

        if (empty($changes['data'])) {
            unset($changes['data'], $was['data']);
        }

        if (! $changes) {
            $this->refuse(__('Nothing has changed yet. Change the entry first, then save it with a time.'));
        }

        $change = new Change(
            id: (string) Str::ulid(),
            entry: $entry->id(),
            collection: $entry->collectionHandle(),
            site: $entry->locale(),
            when: $time,
            user: $user?->id(),
            created: Carbon::now()->utc(),
            changes: $changes,
            before: $was,
        );

        Changes::save($change);

        Toast::success(__('Change scheduled. Until then, visitors see the entry as it is now.'));

        return $this->respond($request, $response, $entry, $change);
    }

    private function time(string $value): Carbon
    {
        try {
            $time = Carbon::parse($value, 'UTC')->utc()->startOfMinute();
        } catch (Throwable) {
            $this->refuse(__('Choose a date and a time.'));
        }

        if ($time->lte(Carbon::now())) {
            $this->refuse(__('Choose a time in the future.'));
        }

        return $time;
    }

    /** Whether a field in the saved form differs from the live entry as the form shows it. */
    private function touched(Request $request, array $shown, array $before, EntryContract $entry, string $key): bool
    {
        // On a localization, starting or stopping to use the origin's value is a change too.
        if ($entry->hasOrigin() && $request->has('_localized')) {
            $localized = in_array($key, (array) $request->input('_localized'), true);

            if ($localized !== array_key_exists($key, $before['data'])) {
                return true;
            }
        }

        if (! $request->has($key)) {
            return false;
        }

        // The Control Panel trims text it receives, so the shown values are trimmed the same way.
        return ! State::same($request->input($key), $this->trim($shown[$key] ?? null));
    }

    private function trim($value)
    {
        if (is_string($value)) {
            return trim($value);
        }

        return is_array($value) ? array_map(fn ($item) => $this->trim($item), $value) : $value;
    }

    /** The values Statamic's edit page loads into the form, made by Statamic's own method. */
    private function formValues(Request $request, EntryContract $entry): array
    {
        $blueprint = $entry->blueprint();

        $extract = function () use ($entry, $blueprint) {
            return $this->extractFromFields($entry, $blueprint);
        };

        return collect($extract->call($request->route()->getController())[0])->all();
    }

    private function restore(EntryContract $entry, array $before): void
    {
        $entry->data($before['data'])->slug($before['slug'])->published($before['published']);

        if ($before['date'] !== null && $entry->collection()->dated()) {
            $entry->date(Carbon::parse($before['date'])->setTimezone(config('app.timezone')));
        }
    }

    /**
     * Statamic's response, with the entry as the form will show it from now on in
     * place of the values that were scheduled, and the new change in the field.
     */
    private function respond(Request $request, JsonResponse $response, EntryContract $entry, Change $change): JsonResponse
    {
        $shown = $entry->fromWorkingCopy();
        $blueprint = $shown->blueprint();

        $extract = function () use ($shown, $blueprint) {
            return $this->extractFromFields($shown, $blueprint);
        };

        [$values, $meta, $extraValues] = $extract->call($request->route()->getController());

        $payload = $response->getData(true);
        $payload['data'] = array_merge((new EntryResource($shown))->resolve()['data'], [
            'values' => $values,
            'meta' => $meta,
            'extraValues' => $extraValues,
        ]);
        $payload['saved'] = true;
        $payload['scheduledChange'] = ['id' => $change->id, 'when' => $change->when->toIso8601String()];

        return $response->setData($payload);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages([ScheduleFieldtype::FIELD => $message]);
    }
}
