<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Throwable;

/**
 * Puts due changes live: the fields a change holds are written to the entry
 * as it is now, so edits made to other fields since it was scheduled stay.
 */
class Applier
{
    public const LOCK = 'karelia-scheduled-changes:apply';

    /**
     * Applies every change that is due, soonest first.
     *
     * @return array<int, array{change: Change, result: string}>
     */
    public static function applyDue(?Carbon $now = null): array
    {
        $lock = Cache::lock(self::LOCK, 300);

        // Another process is applying them right now.
        if (! $lock->get()) {
            return [];
        }

        try {
            return Changes::due($now)
                ->map(fn (Change $change) => ['change' => $change, 'result' => static::apply($change)])
                ->all();
        } finally {
            $lock->release();
        }
    }

    /** @return string applied, missing or failed */
    public static function apply(Change $change): string
    {
        $entry = Entry::find($change->entry);

        if (! $entry) {
            Changes::delete($change->id);
            Log::info("Karelia Scheduled Changes: entry {$change->entry} no longer exists, so its change {$change->id} was dropped.");

            return 'missing';
        }

        try {
            static::write($entry, $change->changes);

            $user = $change->user ? User::find($change->user) : null;

            if ($entry->updateLastModified($user)->save() === false) {
                throw new \RuntimeException('Saving the entry was stopped by another listener.');
            }

            if ($entry->revisionsEnabled()) {
                static::recordRevision($entry, $change, $user);
            }
        } catch (Throwable $e) {
            static::fail($change, $e);

            return 'failed';
        }

        Changes::delete($change->id);

        return 'applied';
    }

    /** Writes the changed fields and properties onto an entry, or onto a working copy's attributes. */
    public static function write(EntryContract $entry, array $changes): void
    {
        foreach ($changes['data'] ?? [] as $key => $value) {
            $value === null ? $entry->remove($key) : $entry->set($key, $value);
        }

        if (array_key_exists('slug', $changes)) {
            $entry->slug($changes['slug']);
        }

        if (array_key_exists('published', $changes)) {
            $entry->published((bool) $changes['published']);
        }

        if (array_key_exists('date', $changes) && $entry->collection()->dated()) {
            $entry->date($changes['date'] ? Carbon::parse($changes['date'])->setTimezone(config('app.timezone')) : null);
        }
    }

    /**
     * With revisions on, the change shows up in the entry's revision history. A working
     * copy nobody saved after the change was scheduled is part of the change, so it goes.
     * A newer one keeps its own edits, and takes the change in every field it had left as
     * it was, so publishing it later does not undo the change.
     */
    private static function recordRevision(EntryContract $entry, Change $change, $user): void
    {
        $entry->makeRevision()
            ->user($user)
            ->message(__('Scheduled change'))
            ->action('publish')
            ->save();

        if (! $workingCopy = $entry->workingCopy()) {
            return;
        }

        if ($workingCopy->date()->lte($change->created)) {
            $entry->deleteWorkingCopy();

            return;
        }

        $attributes = $workingCopy->attributes();

        foreach ($change->changes['data'] ?? [] as $key => $value) {
            if (State::same($attributes['data'][$key] ?? null, $change->before['data'][$key] ?? null)) {
                if ($value === null) {
                    unset($attributes['data'][$key]);
                } else {
                    $attributes['data'][$key] = $value;
                }
            }
        }

        if (array_key_exists('slug', $change->changes) && ($attributes['slug'] ?? null) === ($change->before['slug'] ?? null)) {
            $attributes['slug'] = $change->changes['slug'];
        }

        $workingCopy->attributes($attributes)->save();
    }

    private static function fail(Change $change, Throwable $e): void
    {
        $message = $e->getMessage() ?: get_class($e);

        // Logged once per error, not every minute the scheduler retries it.
        if ($change->error !== $message) {
            Log::error("Karelia Scheduled Changes could not apply change {$change->id} to entry {$change->entry}: {$message}");
            $change->error = $message;
            Changes::save($change);
        }
    }
}
