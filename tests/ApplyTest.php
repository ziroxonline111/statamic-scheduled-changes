<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use KareliaLabs\ScheduledChanges\Applier;
use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\Console\ApplyCommand;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Entry;

/**
 * Changes go live through the scheduled command, or with the first request
 * after their time when the scheduler is not running.
 */
class ApplyTest extends TestCase
{
    private function schedule(array $changes, string $when, string $entry = 'boots'): void
    {
        $this->save($this->super(), Entry::find($entry), $changes, $when)->assertOk();
    }

    #[Test]
    public function the_command_puts_due_changes_live_and_leaves_the_rest_waiting()
    {
        $this->product();
        $this->schedule(['price' => 99], Carbon::now()->addHour()->toIso8601String());
        $this->schedule(['title' => 'Hiking boots, winter edition'], Carbon::now()->addDay()->toIso8601String());

        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('No scheduled changes are due.')->assertSuccessful();
        $this->assertSame(120, Entry::find('boots')->get('price'));

        Carbon::setTestNow(Carbon::now()->addHour());

        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('Applied change')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame(99, $entry->get('price'));
        $this->assertSame('Hiking boots', $entry->get('title'));
        $this->assertStringContainsString('price: 99', $this->file($entry));
        $this->assertCount(1, Changes::all());
    }

    #[Test]
    public function edits_made_after_the_change_was_scheduled_stay()
    {
        $entry = $this->product();
        $super = $this->super();

        $this->schedule(['title' => 'Hiking boots, winter edition'], $this->inAnHour());
        $this->save($super, Entry::find('boots'), ['description' => 'Now with a warm lining.', 'price' => 110])->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame('Hiking boots, winter edition', $entry->get('title'));
        $this->assertSame('Now with a warm lining.', $entry->get('description'));
        $this->assertSame(110, $entry->get('price'));
    }

    #[Test]
    public function several_changes_go_live_in_order_without_undoing_each_other()
    {
        $this->product();

        $this->schedule(['description' => 'Winter sale.'], Carbon::now()->addHours(2)->toIso8601String());
        $this->schedule(['price' => 99], Carbon::now()->addHour()->toIso8601String());
        $this->schedule(['price' => 89], Carbon::now()->addHours(3)->toIso8601String());

        Carbon::setTestNow(Carbon::now()->addHours(4));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame('Winter sale.', $entry->get('description'));
        $this->assertSame(89, $entry->get('price'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function the_live_value_is_replaced_when_the_same_field_was_edited_since()
    {
        $this->product();

        $this->schedule(['price' => 99], $this->inAnHour());
        $this->save($this->super(), Entry::find('boots'), ['price' => 115])->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots')->get('price'));
    }

    #[Test]
    public function a_scheduled_slug_and_unpublishing_go_live()
    {
        $this->product();
        $this->schedule(['slug' => 'winter-boots', 'published' => false], $this->inAnHour());

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame('winter-boots', $entry->slug());
        $this->assertFalse($entry->published());
    }

    #[Test]
    public function the_person_who_scheduled_it_is_recorded_as_the_last_editor()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(\Statamic\Facades\User::findByEmail('super@example.com')->id(), Entry::find('boots')->get('updated_by'));
    }

    #[Test]
    public function a_change_does_not_go_live_when_the_person_who_scheduled_it_is_gone()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        \Statamic\Facades\User::all()->each->delete();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('may no longer make it')->assertFailed();

        $this->assertSame(120, Entry::find('boots')->get('price'));
        $this->assertStringContainsString('price: 120', $this->file(Entry::find('boots')));
        $this->assertSame(Applier::NOT_ALLOWED, Changes::all()->sole()->error);
    }

    #[Test]
    public function a_change_whose_entry_is_gone_is_dropped()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        // Gone without Statamic's delete event, for example removed from the files by hand.
        Entry::find('boots')->deleteQuietly();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('no longer exists')->assertSuccessful();

        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_change_that_cannot_be_saved_is_kept_with_the_reason_and_tried_again()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        Event::listen(EntrySaving::class, fn () => false);

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertFailed();

        $change = Changes::all()->sole();
        $this->assertSame('Saving the entry was stopped by another listener.', $change->error);
        $this->assertStringContainsString('price: 120', $this->file(Entry::find('boots')));
    }

    #[Test]
    public function the_command_runs_every_minute_on_laravels_scheduler()
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'scheduled-changes:apply'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }

    #[Test]
    public function the_command_notes_that_the_scheduler_ran()
    {
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(Carbon::now()->getTimestamp(), Cache::get(ApplyCommand::HEARTBEAT));
    }

    #[Test]
    public function without_the_scheduler_the_first_visit_after_the_time_puts_the_change_live()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        $this->get('/products/boots');
        $this->assertSame(120, Entry::find('boots')->get('price'));

        Carbon::setTestNow(Carbon::now()->addHours(2));

        $this->get('/products/boots');
        $this->assertSame(99, Entry::find('boots')->get('price'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function without_the_scheduler_a_visit_to_the_control_panel_puts_the_change_live_too()
    {
        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());

        Carbon::setTestNow(Carbon::now()->addHours(2));

        $this->fresh()->actingAs($this->super())->get($this->cp('scheduled-changes'))->assertOk();
        $this->assertSame(99, Entry::find('boots')->get('price'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function it_works_on_statamic_core_too()
    {
        config(['statamic.editions.pro' => false]);

        $this->product();
        $this->schedule(['price' => 99], $this->inAnHour());
        $this->assertSame(120, Entry::find('boots')->get('price'));

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots')->get('price'));
    }
}
