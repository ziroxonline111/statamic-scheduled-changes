<?php

namespace KareliaLabs\ScheduledChanges;

use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Fieldtype;

/**
 * The "Schedule changes" field in the sidebar of a published entry: a date and
 * time to save the changes for, and the changes already scheduled for it.
 * Its value is never saved in the entry.
 */
class ScheduleFieldtype extends Fieldtype
{
    public const FIELD = 'karelia_scheduled_at';

    protected static $handle = 'karelia_scheduled_changes';

    protected $selectable = false;

    protected $icon = 'time-clock';

    public static function addTo(Blueprint $blueprint): void
    {
        $blueprint->ensureFieldInTab(self::FIELD, [
            'type' => static::handle(),
            'display' => __('Schedule changes'),
            'listable' => false,
            'localizable' => true,
            'visibility' => 'visible',
        ], 'sidebar');
    }

    public function preProcess($data)
    {
        return null;
    }

    public function process($data)
    {
        return null;
    }

    public function preload()
    {
        $entry = $this->field()?->parent();

        if (! $entry instanceof Entry || ! $entry->id()) {
            return ['changes' => [], 'listUrl' => cp_route('karelia-scheduled-changes.index')];
        }

        $user = User::current();

        return [
            'changes' => Changes::forEntry($entry->id())
                ->map(fn (Change $change) => [
                    'id' => $change->id,
                    'when' => $change->when->toIso8601String(),
                    'fields' => Presenter::labels($entry, $change),
                    'error' => $change->error,
                ])
                ->values()
                ->all(),
            'listUrl' => cp_route('karelia-scheduled-changes.index'),
            'revisions' => $entry->revisionsEnabled(),
            'published' => (bool) $entry->published(),
            'canSchedule' => Scheduling::canSchedule($user, $entry),
        ];
    }
}
