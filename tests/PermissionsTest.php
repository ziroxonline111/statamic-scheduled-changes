<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\ScheduleFieldtype;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * Only people who may edit an entry can schedule, move or cancel a change to
 * it, and the list only shows entries the person may see.
 */
class PermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Collection::make('pages')->title('Pages')->save();

        $this->role('editor', ['view products entries', 'edit products entries']);
        $this->role('viewer', ['view products entries', 'view pages entries']);
        $this->role('pages', ['view pages entries', 'edit pages entries']);

        $this->product();
        $this->save($this->super(), Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();
    }

    private function change()
    {
        return Changes::all()->sole();
    }

    #[Test]
    public function someone_who_may_edit_the_entry_can_schedule_a_change()
    {
        $this->save($this->user('editor@example.com', ['editor']), Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour())->assertOk();

        $this->assertCount(2, Changes::all());
    }

    #[Test]
    public function someone_who_may_only_view_the_entry_cannot_schedule_a_change()
    {
        $viewer = $this->user('viewer@example.com', ['viewer']);
        $payload = $this->form($this->super(), Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour());

        $this->actingAs($viewer)->patchJson($this->cp('collections/products/entries/boots'), $payload)->assertForbidden();

        $this->assertCount(1, Changes::all());
    }

    #[Test]
    public function the_field_is_left_out_for_someone_who_cannot_schedule()
    {
        $page = $this->fresh()->actingAs($this->user('viewer@example.com', ['viewer']))->get($this->cp('collections/products/entries/boots'))->viewData('page');

        $this->assertArrayNotHasKey(ScheduleFieldtype::FIELD, $page['props']['values']);
    }

    #[Test]
    public function the_list_shows_only_entries_the_person_may_see()
    {
        Entry::make()->collection('pages')->id('welcome')->slug('welcome')->published(true)->data(['title' => 'Welcome'])->save();
        $this->save($this->super(), Entry::find('welcome'), ['title' => 'Welcome back'], $this->inAnHour())->assertOk();

        $this->actingAs($this->user('pages@example.com', ['pages']))
            ->getJson($this->cp('scheduled-changes/list'))
            ->assertOk()
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.entry.title', 'Welcome');

        $this->actingAs($this->user('editor@example.com', ['editor']))
            ->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.entry.title', 'Hiking boots')
            ->assertJsonPath('changes.0.canMove', true)
            ->assertJsonPath('changes.0.canCancel', true);

        $this->actingAs($this->user('viewer@example.com', ['viewer']))
            ->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonCount(2, 'changes')
            ->assertJsonPath('changes.0.canMove', false)
            ->assertJsonPath('changes.0.canCancel', false);
    }

    #[Test]
    public function someone_who_may_only_view_the_entry_cannot_move_or_cancel_its_change()
    {
        $viewer = $this->user('viewer@example.com', ['viewer']);
        $id = $this->change()->id;

        $this->actingAs($viewer)->patchJson($this->cp("scheduled-changes/{$id}"), ['when' => now()->addDay()->toIso8601String()])->assertForbidden();
        $this->actingAs($viewer)->deleteJson($this->cp("scheduled-changes/{$id}"))->assertForbidden();

        $this->assertSame('2026-12-19T13:00:00+00:00', $this->change()->when->toIso8601String());
    }

    #[Test]
    public function someone_who_may_not_see_the_entry_gets_not_found()
    {
        $outsider = $this->user('pages@example.com', ['pages']);
        $id = $this->change()->id;

        $this->actingAs($outsider)->deleteJson($this->cp("scheduled-changes/{$id}"))->assertNotFound();
        $this->assertCount(1, Changes::all());
    }

    #[Test]
    public function someone_who_may_edit_the_entry_can_move_and_cancel_its_change()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $id = $this->change()->id;

        $this->actingAs($editor)
            ->patchJson($this->cp("scheduled-changes/{$id}"), ['when' => '2026-12-24T08:30:00.000Z'])
            ->assertOk()
            ->assertJsonPath('changes.0.when', '2026-12-24T08:30:00+00:00');

        $this->actingAs($editor)->deleteJson($this->cp("scheduled-changes/{$id}"))->assertOk()->assertJsonCount(0, 'changes');

        $this->assertCount(0, Changes::all());
        $this->assertSame(120, Entry::find('boots')->get('price'));
    }

    #[Test]
    public function a_change_cannot_be_moved_into_the_past()
    {
        $id = $this->change()->id;

        $this->actingAs($this->super())
            ->patchJson($this->cp("scheduled-changes/{$id}"), ['when' => now()->subMinute()->toIso8601String()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['when' => 'Choose a time in the future.']);
    }

    #[Test]
    public function the_page_renders()
    {
        $this->actingAs($this->super())
            ->get($this->cp('scheduled-changes'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('statamic-scheduled-changes::Index')
                ->has('changes', 1)
                ->where('changes.0.fields.0.label', 'Price')
                ->where('changes.0.fields.0.from', '120')
                ->where('changes.0.fields.0.to', '99')
                ->where('changes.0.fields.0.edited', false)
                ->where('scheduler.running', false)
            );
    }

    #[Test]
    public function the_list_says_when_a_field_was_edited_in_the_live_entry_since()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 115])->assertOk();

        $this->actingAs($this->super())
            ->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonPath('changes.0.fields.0.edited', true)
            ->assertJsonPath('changes.0.fields.0.from', '115')
            ->assertJsonPath('changes.0.fields.0.to', '99');
    }
}
