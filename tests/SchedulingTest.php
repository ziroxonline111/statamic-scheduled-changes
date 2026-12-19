<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\ScheduleFieldtype;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

/**
 * Saving a published entry with a time keeps the change for later and leaves
 * the live entry exactly as it was.
 */
class SchedulingTest extends TestCase
{
    #[Test]
    public function guests_are_sent_to_the_login()
    {
        $this->get($this->cp('scheduled-changes'))->assertRedirect();
        $this->patchJson($this->cp('collections/products/entries/'.$this->product()->id()), [ScheduleFieldtype::FIELD => $this->inAnHour()])->assertUnauthorized();

        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_save_with_a_time_schedules_the_change_and_leaves_the_live_entry_alone()
    {
        $entry = $this->product();
        $file = $this->file($entry);

        $response = $this->save($this->super(), $entry, ['price' => 99], $this->inAnHour())
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('data.values.price', 120)
            ->assertJsonPath('data.values.'.ScheduleFieldtype::FIELD, null)
            ->assertJsonPath('_toasts.0.type', 'success');

        $this->assertSame($file, $this->file($entry));
        $this->assertSame(120, Entry::find('boots')->get('price'));

        $change = Changes::all()->sole();
        $this->assertSame(['data' => ['price' => 99]], $change->changes);
        $this->assertSame(['data' => ['price' => 120]], $change->before);
        $this->assertSame('2026-12-19T13:00:00+00:00', $change->when->toIso8601String());
        $this->assertSame($response->json('scheduledChange.id'), $change->id);

        // The field in the form lists the new change.
        $this->assertSame([$change->id], collect($response->json('data.meta.'.ScheduleFieldtype::FIELD.'.changes'))->pluck('id')->all());
    }

    #[Test]
    public function only_the_fields_the_editor_changed_are_part_of_the_change()
    {
        // The description ends with a line break in the file, which the form does not send back,
        // and the toggle has no value yet, which the form fills in.
        $entry = $this->product();

        $this->save($this->super(), $entry, ['title' => 'Hiking boots, winter edition'], $this->inAnHour())->assertOk();

        $this->assertSame(['data' => ['title' => 'Hiking boots, winter edition']], Changes::all()->sole()->changes);
    }

    #[Test]
    public function a_save_without_a_time_saves_as_usual_and_never_writes_the_field()
    {
        $entry = $this->product();

        $this->save($this->super(), $entry, ['price' => 99])->assertOk();

        $this->assertSame(99, Entry::find('boots')->get('price'));
        $this->assertStringNotContainsString(ScheduleFieldtype::FIELD, $this->file($entry));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_time_in_the_past_is_refused()
    {
        $entry = $this->product();

        $this->save($this->super(), $entry, ['price' => 99], Carbon::now()->subMinute()->toIso8601String())
            ->assertStatus(422)
            ->assertJsonValidationErrors([ScheduleFieldtype::FIELD => 'Choose a time in the future.']);

        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_time_that_is_not_a_time_is_refused()
    {
        $this->save($this->super(), $this->product(), ['price' => 99], 'next friday-ish')
            ->assertStatus(422)
            ->assertJsonValidationErrors([ScheduleFieldtype::FIELD]);
    }

    #[Test]
    public function saving_with_a_time_but_no_change_is_refused()
    {
        $entry = $this->product();
        $file = $this->file($entry);

        $this->save($this->super(), $entry, [], $this->inAnHour())
            ->assertStatus(422)
            ->assertJsonValidationErrors([ScheduleFieldtype::FIELD => 'Nothing has changed yet. Change the entry first, then save it with a time.']);

        $this->assertSame($file, $this->file($entry));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function an_invalid_change_is_refused_by_statamic_and_nothing_is_scheduled()
    {
        $entry = $this->product();

        $this->save($this->super(), $entry, ['title' => ''], $this->inAnHour())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title']);

        $this->assertCount(0, Changes::all());
        $this->assertSame('Hiking boots', Entry::find('boots')->get('title'));
    }

    #[Test]
    public function a_draft_cannot_have_a_scheduled_change()
    {
        $entry = $this->product(published: false);

        $this->save($this->super(), $entry, ['price' => 99], $this->inAnHour())
            ->assertStatus(422)
            ->assertJsonValidationErrors([ScheduleFieldtype::FIELD => 'Only published entries can have scheduled changes. Save a draft as usual.']);

        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function the_field_shows_on_a_published_entry()
    {
        $this->product();

        $page = $this->actingAs($this->super())->get($this->cp('collections/products/entries/boots'))->viewData('page');

        $this->assertArrayHasKey(ScheduleFieldtype::FIELD, $page['props']['values']);
    }

    #[Test]
    public function the_field_does_not_show_on_a_draft()
    {
        $this->product('sandals', published: false);

        $page = $this->actingAs($this->super())->get($this->cp('collections/products/entries/sandals'))->viewData('page');

        $this->assertArrayNotHasKey(ScheduleFieldtype::FIELD, $page['props']['values']);
    }

    #[Test]
    public function the_slug_and_unpublishing_can_be_scheduled_too()
    {
        $entry = $this->product();

        $this->save($this->super(), $entry, ['slug' => 'winter-boots', 'published' => false], $this->inAnHour())->assertOk();

        $change = Changes::all()->sole();
        $this->assertSame(['slug' => 'winter-boots', 'published' => false], $change->changes);
        $this->assertTrue(Entry::find('boots')->published());
        $this->assertSame('boots', Entry::find('boots')->slug());
    }

    #[Test]
    public function several_changes_can_wait_for_one_entry()
    {
        $entry = $this->product();
        $super = $this->super();

        $this->save($super, $entry, ['price' => 99], Carbon::now()->addDays(2)->toIso8601String())->assertOk();
        $this->save($super, Entry::find('boots'), ['price' => 89], Carbon::now()->addDay()->toIso8601String())->assertOk();

        $this->assertSame([89, 99], Changes::forEntry('boots')->map(fn ($c) => $c->changes['data']['price'])->all());
    }

    #[Test]
    public function deleting_the_entry_drops_its_changes()
    {
        $entry = $this->product();
        $other = $this->product('sandals', ['title' => 'Sandals']);
        $super = $this->super();

        $this->save($super, $entry, ['price' => 99], $this->inAnHour())->assertOk();
        $this->save($super, $other, ['price' => 45], $this->inAnHour())->assertOk();

        Entry::find('boots')->delete();

        $this->assertSame(['sandals'], Changes::all()->pluck('entry')->all());
    }
}
