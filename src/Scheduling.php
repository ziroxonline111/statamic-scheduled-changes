<?php

namespace KareliaLabs\ScheduledChanges;

use Statamic\Contracts\Auth\User;
use Statamic\Contracts\Entries\Entry;

/**
 * Who may do what. Scheduling a change, moving it and cancelling it need the
 * same rights as editing the entry. With revisions on, saving only makes a
 * working copy, so scheduling there also needs the right to publish.
 */
class Scheduling
{
    public static function canSchedule(?User $user, Entry $entry): bool
    {
        if (! $user || ! $user->can('edit', $entry)) {
            return false;
        }

        return ! $entry->revisionsEnabled() || $user->can('publish', $entry);
    }

    public static function canCancel(?User $user, Entry $entry): bool
    {
        return $user && $user->can('edit', $entry);
    }

    public static function canSee(?User $user, Entry $entry): bool
    {
        return $user && $user->can('view', $entry);
    }
}
