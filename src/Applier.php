<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Support\Arr;
use Throwable;

/**
 * Puts due changes live: the fields a change holds are written to the entry
 * as it is now, so edits made to other fields since it was scheduled stay.
 *
 * A change goes live only if the person who scheduled it may still make it,
 * with the permissions and the revisions setting as they are at that time,
 * and only if its values still pass the rules of their fields. Otherwise it
 * stays on the list with the reason, and the entry is left as it is.
 */
class Applier
{
    public const LOCK = 'karelia-scheduled-changes:apply';

    public const NOT_ALLOWED = 'The person who scheduled this change may no longer make it. Move it to schedule it again, or cancel it.';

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
            $user = $change->user ? User::find($change->user) : null;

            if (! Scheduling::canSchedule($user, $entry)) {
                throw new RuntimeException(__(self::NOT_ALLOWED));
            }

            static::validate($entry, $change);

            static::write($entry, $change->changes);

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

    /** Marks the changes of a person who was deleted: they may no longer make them. */
    public static function refuseChangesOf(string $user): int
    {
        $changes = Changes::all()->filter(fn (Change $change) => $change->user === $user);

        $changes->each(fn (Change $change) => static::fail($change, new RuntimeException(__(self::NOT_ALLOWED))));

        return $changes->count();
    }

    /**
     * The values the change gives its fields must pass the rules those fields have
     * now, checked as when the entry is saved in the Control Panel. Only the fields
     * in the change are checked: a rule added to another field since does not hold
     * the change back. Nothing is written to the entry here.
     */
    private static function validate(EntryContract $entry, Change $change): void
    {
        $fields = $entry->blueprint()->fields()->addValues(static::formValues($entry, $change));

        $statamic = $fields->validator()
            ->withRules(Entry::updateRules($entry->collection(), $entry))
            ->withReplacements([
                'id' => $entry->id(),
                'collection' => $entry->collectionHandle(),
                'site' => $entry->locale(),
            ]);

        $keys = $change->keys();
        $rules = collect($statamic->rules())
            ->filter(fn ($rules, $key) => collect($keys)->contains(fn ($handle) => $key === $handle || str_starts_with((string) $key, $handle.'.')))
            ->all();

        $validator = Validator::make($fields->preProcessValidatables()->values()->all(), $rules, [], $statamic->attributes());

        if ($validator->fails()) {
            throw new RuntimeException(__('The scheduled values are no longer valid: :errors', ['errors' => implode(' ', $validator->errors()->all())]));
        }
    }

    /**
     * The entry's values as its edit form would show them with the change written:
     * its own data over its origin's, prepared by each field as for the form.
     */
    private static function formValues(EntryContract $entry, Change $change): array
    {
        $data = $entry->data()->all();

        foreach ($change->changes['data'] ?? [] as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
            } else {
                $data[$key] = $value;
            }
        }

        $values = collect($entry->isRoot() ? Arr::removeNullValues($data) : $data);

        for ($origin = $entry->origin(); $origin; $origin = $origin->origin()) {
            $own = $origin->data()->all();
            $values = collect($origin->isRoot() ? Arr::removeNullValues($own) : $own)->merge($values);
        }

        $values = $values->all();

        if ($entry->collection()->dated()) {
            $date = array_key_exists('date', $change->changes)
                ? ($change->changes['date'] ? Carbon::parse($change->changes['date']) : null)
                : $entry->date();

            $values['date'] = $date ? substr($date->copy()->setTimezone(config('app.timezone'))->toDateTimeString(), 0, 19) : null;
        }

        return $entry->blueprint()->setParent($entry)->fields()->addValues($values)->preProcess()->values()->merge([
            'title' => $values['title'] ?? null,
            'slug' => array_key_exists('slug', $change->changes) ? $change->changes['slug'] : $entry->slug(),
            'published' => array_key_exists('published', $change->changes) ? (bool) $change->changes['published'] : $entry->published(),
        ])->all();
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
        $reason = static::withoutSiteFolder($message);

        // Logged once per error, not every minute the scheduler retries it.
        if ($change->error !== $reason) {
            Log::error("Karelia Scheduled Changes cannot apply change {$change->id} to entry {$change->entry}: {$message}");
            $change->error = $reason;
            Changes::save($change);
        }
    }

    /**
     * The reason as the Control Panel list shows it, without the site's folder on the
     * server, which an error such as a file that could not be written may name.
     */
    private static function withoutSiteFolder(string $message): string
    {
        foreach (array_unique([base_path(), str_replace('\\', '/', base_path())]) as $folder) {
            $message = preg_replace('~'.preg_quote($folder, '~').'(?:[/\\\\]|(?![\w.-]))~i', '', $message);
        }

        return $message;
    }
}
