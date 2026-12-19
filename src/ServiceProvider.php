<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Facades\Event;
use KareliaLabs\ScheduledChanges\Console\ApplyCommand;
use KareliaLabs\ScheduledChanges\Http\Middleware\ApplyDueChanges;
use KareliaLabs\ScheduledChanges\Http\Middleware\ScheduleOnSave;
use Statamic\Contracts\Entries\Entry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaving;
use Statamic\Events\RevisionSaving;
use Statamic\Events\UserDeleted;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\User;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;

class ServiceProvider extends AddonServiceProvider
{
    protected $vite = [
        'input' => [
            'resources/js/addon.js',
            'resources/css/addon.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    protected $fieldtypes = [
        ScheduleFieldtype::class,
    ];

    protected $commands = [
        ApplyCommand::class,
    ];

    protected $middlewareGroups = [
        'statamic.cp.authenticated' => [
            ScheduleOnSave::class,
        ],
        // Without the scheduler, the next request to the front end or the Control Panel
        // puts a due change live.
        'web' => [
            ApplyDueChanges::class,
        ],
        'statamic.cp' => [
            ApplyDueChanges::class,
        ],
    ];

    protected function schedule($schedule)
    {
        $schedule->command(ApplyCommand::class)->everyMinute()->withoutOverlapping();
    }

    public function bootAddon()
    {
        // The field only shows on published entries, for people who may schedule changes to them.
        Event::listen(EntryBlueprintFound::class, function (EntryBlueprintFound $event) {
            $entry = $event->entry;

            if ($entry instanceof Entry && $entry->id() && $entry->published() && Statamic::isCpRoute()
                && Scheduling::canSchedule(User::current(), $entry)) {
                ScheduleFieldtype::addTo($event->blueprint);
            }
        });

        // A save with a time stops here, before anything is written. Every other
        // save goes on as usual, without the field's value.
        Event::listen(EntrySaving::class, function (EntrySaving $event) {
            if (Capture::isFor($event->entry->id())) {
                Capture::record(State::ofEntry($event->entry));

                return false;
            }

            $event->entry->remove(ScheduleFieldtype::FIELD);
        });

        // With revisions on, Statamic saves a working copy instead of the entry.
        Event::listen(RevisionSaving::class, function (RevisionSaving $event) {
            $attributes = $event->revision->attributes();

            if ($event->revision->action() === 'working' && Capture::isFor($attributes['id'] ?? null)) {
                Capture::record(State::ofRevision($attributes, Capture::before()));

                return false;
            }

            if (is_array($attributes['data'] ?? null) && array_key_exists(ScheduleFieldtype::FIELD, $attributes['data'])) {
                unset($attributes['data'][ScheduleFieldtype::FIELD]);
                $event->revision->attributes($attributes);
            }
        });

        Event::listen(EntryDeleted::class, fn (EntryDeleted $event) => Changes::deleteForEntry($event->entry->id()));

        // The changes of a person who is deleted no longer go live, until someone moves them.
        Event::listen(UserDeleted::class, fn (UserDeleted $event) => Applier::refuseChangesOf((string) $event->user->id()));

        Nav::extend(function ($nav) {
            $nav->content(__('Scheduled Changes'))
                ->route('karelia-scheduled-changes.index')
                ->icon('time-clock');
        });
    }
}
