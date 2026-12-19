<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\YAML;
use Throwable;

/**
 * Scheduled changes are kept one file each in storage/statamic/scheduled-changes,
 * next to Statamic's own revisions. The time of the next one is cached, so a
 * page view only reads one cache key to know whether anything is due.
 */
class Changes
{
    public const NEXT_KEY = 'karelia-scheduled-changes:next';

    public static function path(): string
    {
        return storage_path('statamic/scheduled-changes');
    }

    /** @return Collection<int, Change> Every change, soonest first. */
    public static function all(): Collection
    {
        if (! File::isDirectory(static::path())) {
            return collect();
        }

        return collect(File::files(static::path()))
            ->filter(fn ($file) => $file->getExtension() === 'yaml')
            ->map(fn ($file) => static::read($file->getPathname()))
            ->filter()
            ->sortBy(fn (Change $change) => $change->when->getTimestamp().'-'.$change->created->getTimestamp())
            ->values();
    }

    public static function find(string $id): ?Change
    {
        if (! static::validId($id)) {
            return null;
        }

        $path = static::file($id);

        return File::exists($path) ? static::read($path) : null;
    }

    /** @return Collection<int, Change> */
    public static function forEntry(string $entry): Collection
    {
        return static::all()->filter(fn (Change $change) => $change->entry === $entry)->values();
    }

    /** @return Collection<int, Change> */
    public static function due(?Carbon $now = null): Collection
    {
        return static::all()->filter(fn (Change $change) => $change->isDue($now))->values();
    }

    public static function save(Change $change): void
    {
        File::ensureDirectoryExists(static::path());

        // Written to a temporary file first, so a half-written change is never read.
        $temporary = static::file($change->id).'.tmp';
        File::put($temporary, YAML::dump($change->toArray()));
        File::move($temporary, static::file($change->id));

        static::forgetNext();
    }

    public static function delete(string $id): void
    {
        if (static::validId($id)) {
            File::delete(static::file($id));
        }

        static::forgetNext();
    }

    public static function deleteForEntry(string $entry): int
    {
        $changes = static::forEntry($entry);

        $changes->each(fn (Change $change) => static::delete($change->id));

        return $changes->count();
    }

    /**
     * When the next change is due, or null when nothing is scheduled. A change
     * that failed is left to the scheduler, which retries it every minute.
     */
    public static function next(): ?Carbon
    {
        $timestamp = Cache::rememberForever(self::NEXT_KEY, function () {
            return static::all()->first(fn (Change $change) => $change->error === null)?->when->getTimestamp() ?? 0;
        });

        return $timestamp ? Carbon::createFromTimestamp($timestamp, 'UTC') : null;
    }

    public static function forgetNext(): void
    {
        Cache::forget(self::NEXT_KEY);
    }

    private static function file(string $id): string
    {
        return static::path().DIRECTORY_SEPARATOR.$id.'.yaml';
    }

    /** Ids are ULIDs: anything else never reaches the file system. */
    private static function validId(string $id): bool
    {
        return (bool) preg_match('/^[0-9A-Za-z]{26}$/', $id);
    }

    private static function read(string $path): ?Change
    {
        try {
            $data = YAML::parse(File::get($path));

            return is_array($data) && isset($data['id'], $data['entry'], $data['when']) ? Change::fromArray($data) : null;
        } catch (Throwable $e) {
            Log::warning('Karelia Scheduled Changes could not read '.basename($path).': '.$e->getMessage());

            return null;
        }
    }
}
