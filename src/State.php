<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Carbon;
use Statamic\Contracts\Entries\Entry;

/**
 * What a change is made of, read from an entry or from the working copy
 * Statamic would have saved, and the difference between two of them.
 */
class State
{
    /** Kept up to date by Statamic itself, or not part of an entry's content. */
    public const IGNORED = ['updated_at', 'updated_by', 'blueprint', 'id'];

    public static function ofEntry(Entry $entry): array
    {
        return [
            'data' => $entry->data()->all(),
            'slug' => $entry->slug(),
            'published' => (bool) $entry->published(),
            'date' => $entry->collection()->dated() && $entry->date() ? $entry->date()->copy()->utc()->toIso8601String() : null,
        ];
    }

    /** The working copy Statamic was about to save, with revisions on. */
    public static function ofRevision(array $attributes, array $before): array
    {
        $date = $attributes['date'] ?? null;

        return [
            'data' => (array) ($attributes['data'] ?? []),
            'slug' => $attributes['slug'] ?? $before['slug'],
            'published' => (bool) ($attributes['published'] ?? $before['published']),
            'date' => $date !== null ? Carbon::createFromTimestamp($date, 'UTC')->toIso8601String() : $before['date'],
        ];
    }

    /**
     * The fields and properties that differ, as [changes, before]. A field that
     * is emptied is null in the changes, so it is removed when the change goes live.
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        $was = [];

        $keys = array_unique(array_merge(array_keys($before['data']), array_keys($after['data'])));

        foreach ($keys as $key) {
            if (in_array($key, self::IGNORED, true) || $key === ScheduleFieldtype::FIELD) {
                continue;
            }

            $old = $before['data'][$key] ?? null;
            $new = $after['data'][$key] ?? null;

            if (! static::same($old, $new)) {
                $changes['data'][$key] = static::isEmpty($new) ? null : $new;
                $was['data'][$key] = static::isEmpty($old) ? null : $old;
            }
        }

        foreach (Change::PROPERTIES as $property) {
            if (($before[$property] ?? null) !== ($after[$property] ?? null)) {
                $changes[$property] = $after[$property];
                $was[$property] = $before[$property];
            }
        }

        return [$changes, $was];
    }

    public static function same($a, $b): bool
    {
        return json_encode(static::normalize($a)) === json_encode(static::normalize($b));
    }

    public static function isEmpty($value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** Key order, number types, trailing white space and the kind of empty value do not make a change. */
    private static function normalize($value)
    {
        if (static::isEmpty($value)) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        // A text saved from the form loses the line break a file may end with.
        if (is_string($value)) {
            return rtrim($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn ($item) => static::normalize($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
