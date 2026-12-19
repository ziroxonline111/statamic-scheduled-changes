<?php

namespace KareliaLabs\ScheduledChanges;

/**
 * While a save with a time is on its way through Statamic's own entry
 * controller, this holds the live entry as it was, and receives what
 * Statamic was about to write instead of letting it be written.
 */
class Capture
{
    private static ?array $current = null;

    public static function begin(string $entry, array $before): void
    {
        static::$current = ['entry' => $entry, 'before' => $before, 'after' => null];
    }

    public static function isFor(?string $entry): bool
    {
        return static::$current !== null && $entry !== null && static::$current['entry'] === $entry && static::$current['after'] === null;
    }

    public static function before(): ?array
    {
        return static::$current['before'] ?? null;
    }

    public static function record(array $after): void
    {
        if (static::$current !== null) {
            static::$current['after'] = $after;
        }
    }

    /** Ends the capture and returns what Statamic would have saved, if it got that far. */
    public static function end(): ?array
    {
        $after = static::$current['after'] ?? null;

        static::$current = null;

        return $after;
    }
}
