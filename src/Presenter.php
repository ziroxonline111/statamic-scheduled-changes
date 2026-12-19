<?php

namespace KareliaLabs\ScheduledChanges;

use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Support\Str;

/**
 * Turns changes into what the Control Panel shows: field names as editors know
 * them, short before and after values, and what has been edited since.
 */
class Presenter
{
    /** @return string[] */
    public static function labels(Entry $entry, Change $change): array
    {
        return array_map(fn ($key) => static::label($entry, $key, $change), $change->keys());
    }

    public static function row(Entry $entry, Change $change, ?UserContract $viewer): array
    {
        $live = State::ofEntry($entry);
        $user = $change->user ? User::find($change->user) : null;

        return [
            'id' => $change->id,
            'when' => $change->when->toIso8601String(),
            'due' => $change->isDue(),
            'error' => $change->error,
            'entry' => [
                'title' => (string) ($entry->value('title') ?: $entry->slug() ?: $entry->id()),
                'editUrl' => $entry->editUrl(),
                'url' => $entry->absoluteUrl(),
                'collection' => $entry->collection()->title(),
                'site' => Site::hasMultiple() ? $entry->site()->name() : null,
            ],
            'scheduledBy' => $user?->name() ?? $user?->email(),
            'scheduledAt' => $change->created->toIso8601String(),
            'fields' => collect($change->keys())->map(fn ($key) => [
                'label' => static::label($entry, $key, $change),
                // The value now, which is what the change replaces.
                'from' => static::preview(static::value($live, $key)),
                'to' => static::preview(static::value($change->changes, $key)),
                // Someone changed this field in the live entry after the change was scheduled.
                'edited' => ! State::same(static::value($live, $key), static::value($change->before, $key)),
            ])->all(),
            'canMove' => Scheduling::canSchedule($viewer, $entry),
            'canCancel' => Scheduling::canCancel($viewer, $entry),
        ];
    }

    private static function label(Entry $entry, string $key, Change $change): string
    {
        if (in_array($key, Change::PROPERTIES, true) && ! array_key_exists($key, $change->changes['data'] ?? [])) {
            return match ($key) {
                'slug' => __('Slug'),
                'date' => __('Date'),
                'published' => __('Published'),
            };
        }

        return (string) ($entry->blueprint()->field($key)?->display() ?: Str::headline($key));
    }

    private static function value(array $state, string $key)
    {
        if (array_key_exists('data', $state) && array_key_exists($key, $state['data'] ?? [])) {
            return $state['data'][$key];
        }

        return in_array($key, Change::PROPERTIES, true) ? ($state[$key] ?? null) : null;
    }

    /** A short text for plain values. Longer content, such as Bard or a replicator, has none. */
    private static function preview($value): ?string
    {
        if (is_bool($value)) {
            return $value ? __('On') : __('Off');
        }

        if (is_array($value) && array_is_list($value) && collect($value)->every(fn ($item) => is_scalar($item))) {
            $value = implode(', ', $value);
        }

        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));

        return Str::limit($text, 80);
    }
}
