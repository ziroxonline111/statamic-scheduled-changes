<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use KareliaLabs\ScheduledChanges\Applier;
use KareliaLabs\ScheduledChanges\Changes;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * A change goes live only if the person who scheduled it may still make it,
 * and only with values its fields still accept. Otherwise it stays on the
 * list with the reason, and the entry is left as it is.
 */
class GoingLiveChecksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->role('editor', ['view products entries', 'edit products entries']);
        $this->role('writer', ['view products entries', 'edit products entries']);
        $this->role('publisher', ['view products entries', 'edit products entries', 'publish products entries']);
        $this->product();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('framework/testing/scheduled-changes-revisions'));

        parent::tearDown();
    }

    private function revisionsOn(): void
    {
        config([
            'statamic.revisions.enabled' => true,
            'statamic.revisions.path' => storage_path('framework/testing/scheduled-changes-revisions'),
        ]);
    }

    private function later(): void
    {
        Carbon::setTestNow(Carbon::now()->addHours(2));
    }

    #[Test]
    public function the_change_of_an_editor_who_may_still_make_it_goes_live()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $this->save($editor, Entry::find('boots'), ['price' => 99, 'title' => 'Winter boots'], $this->inAnHour())->assertOk();

        $this->later();
        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('Applied change')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame(99, $entry->get('price'));
        $this->assertSame('Winter boots', $entry->get('title'));
        $this->assertStringContainsString('price: 99', $this->file($entry));
        $this->assertSame($editor->id(), $entry->get('updated_by'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function the_change_of_a_publisher_goes_live_with_revisions_on()
    {
        $this->revisionsOn();
        Collection::find('products')->revisionsEnabled(true)->save();

        $publisher = $this->user('publisher@example.com', ['publisher']);
        $this->save($publisher, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        $this->later();
        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('Applied change')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots')->get('price'));
        $this->assertSame($publisher->id(), Entry::find('boots')->get('updated_by'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_change_does_not_go_live_once_the_person_who_scheduled_it_may_no_longer_make_it()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $this->save($editor, Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour())->assertOk();

        // The editors lose the right to edit products.
        Role::find('editor')->permissions(['access cp', 'view products entries'])->save();
        $this->save($editor, Entry::find('boots'), ['title' => 'Summer boots'], $this->inAnHour())->assertForbidden();

        $this->later();
        $this->assertSame('failed', Applier::applyDue()[0]['result']);

        $this->assertSame('Hiking boots', Entry::find('boots')->get('title'));
        $this->assertStringNotContainsString('Winter boots', $this->file(Entry::find('boots')));
        $this->assertSame(Applier::NOT_ALLOWED, Changes::all()->sole()->error);
        $this->assertNull(Changes::next(), 'A change that failed is not what the next request waits for.');

        // The list shows why, to everyone who may see it.
        $this->actingAs($this->super())->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonPath('changes.0.error', Applier::NOT_ALLOWED);
    }

    #[Test]
    public function someone_who_may_make_the_change_can_schedule_it_again_by_moving_it()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $this->save($editor, Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour())->assertOk();
        Role::find('editor')->permissions(['access cp', 'view products entries'])->save();

        $this->later();
        Applier::applyDue();
        $id = Changes::all()->sole()->id;

        $admin = $this->super();
        $this->actingAs($admin)
            ->patchJson($this->cp("scheduled-changes/{$id}"), ['when' => Carbon::now()->addHour()->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('changes.0.error', null)
            ->assertJsonPath('changes.0.scheduledBy', 'super@example.com');

        $this->assertSame($admin->id(), Changes::find($id)->user);

        $this->later();
        $this->assertSame('applied', Applier::applyDue()[0]['result']);
        $this->assertSame('Winter boots', Entry::find('boots')->get('title'));
        $this->assertSame($admin->id(), Entry::find('boots')->get('updated_by'));
    }

    #[Test]
    public function moving_a_change_whose_author_may_still_make_it_keeps_its_author()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $this->save($editor, Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour())->assertOk();
        $id = Changes::all()->sole()->id;

        $this->actingAs($this->super())
            ->patchJson($this->cp("scheduled-changes/{$id}"), ['when' => Carbon::now()->addDay()->toIso8601String()])
            ->assertOk();

        $this->assertSame($editor->id(), Changes::find($id)->user);
    }

    #[Test]
    public function the_changes_of_a_person_who_is_deleted_are_marked_at_once()
    {
        $editor = $this->user('editor@example.com', ['editor']);
        $this->save($editor, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();
        $this->save($this->super(), Entry::find('boots'), ['title' => 'Winter boots'], $this->inAnHour())->assertOk();

        User::find($editor->id())->delete();

        $changes = Changes::all()->keyBy(fn ($change) => $change->keys()[0]);
        $this->assertSame(Applier::NOT_ALLOWED, $changes['price']->error);
        $this->assertNull($changes['title']->error);

        $this->later();
        Applier::applyDue();

        $this->assertSame(120, Entry::find('boots')->get('price'));
        $this->assertSame('Winter boots', Entry::find('boots')->get('title'));
        $this->assertSame(Applier::NOT_ALLOWED, Changes::all()->sole()->error);
    }

    #[Test]
    public function turning_revisions_on_holds_back_the_changes_of_people_who_may_not_publish()
    {
        $this->revisionsOn();
        $writer = $this->user('writer@example.com', ['writer']);

        // Revisions are off for products, so a writer may schedule.
        $this->save($writer, Entry::find('boots'), ['price' => 1], $this->inAnHour())->assertOk();

        // Revisions are turned on, so that a writer's edits need a publisher.
        Collection::find('products')->revisionsEnabled(true)->save();
        $this->save($writer, Entry::find('boots'), ['price' => 3], $this->inAnHour())->assertForbidden();

        $this->later();
        $this->assertSame('failed', Applier::applyDue()[0]['result']);

        $this->assertSame(120, Entry::find('boots')->get('price'));
        $this->assertSame(Applier::NOT_ALLOWED, Changes::all()->sole()->error);
    }

    #[Test]
    public function cancelling_needs_the_same_rights_as_scheduling()
    {
        $this->revisionsOn();
        Collection::find('products')->revisionsEnabled(true)->save();

        $this->save($this->user('publisher@example.com', ['publisher']), Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();
        $id = Changes::all()->sole()->id;

        $writer = $this->user('writer@example.com', ['writer']);
        $this->actingAs($writer)->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonPath('changes.0.canMove', false)
            ->assertJsonPath('changes.0.canCancel', false);
        $this->actingAs($writer)->deleteJson($this->cp("scheduled-changes/{$id}"))->assertForbidden();
        $this->assertCount(1, Changes::all());

        $this->actingAs(User::findByEmail('publisher@example.com'))->deleteJson($this->cp("scheduled-changes/{$id}"))->assertOk();
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function a_change_whose_values_no_longer_pass_their_fields_rules_does_not_go_live()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 5], $this->inAnHour())->assertOk();

        // The price must now be at least 100, as a save in the Control Panel confirms.
        Entry::find('boots')->blueprint()->ensureFieldHasConfig('price', ['validate' => 'min:100'])->save();
        $this->save($this->super(), Entry::find('boots'), ['price' => 6])->assertStatus(422);

        $this->later();
        $this->assertSame('failed', Applier::applyDue()[0]['result']);

        $this->assertSame(120, Entry::find('boots')->get('price'));
        $error = Changes::all()->sole()->error;
        $this->assertStringStartsWith('The scheduled values are no longer valid:', $error);
        $this->assertStringContainsString('at least 100', $error);
    }

    #[Test]
    public function rules_of_fields_outside_the_change_do_not_hold_it_back()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 150], $this->inAnHour())->assertOk();
        $this->save($this->super(), Entry::find('boots'), ['title' => 'Winter boots'], Carbon::now()->addMinutes(90)->toIso8601String())->assertOk();

        Entry::find('boots')->blueprint()
            ->ensureFieldHasConfig('price', ['validate' => 'min:100'])
            ->ensureFieldHasConfig('on_sale', ['validate' => 'accepted'])
            ->save();

        $this->later();
        $results = collect(Applier::applyDue())->pluck('result')->all();

        $this->assertSame(['applied', 'applied'], $results);
        $this->assertSame(150, Entry::find('boots')->get('price'));
        $this->assertSame('Winter boots', Entry::find('boots')->get('title'));
    }

    #[Test]
    public function the_list_does_not_show_the_sites_folder_on_the_server()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        $page = $this->actingAs($this->super())->get($this->cp('scheduled-changes'))->assertOk();
        $html = $page->getContent();
        $props = json_encode($page->viewData('page')['props']);

        foreach ([base_path(), str_replace('\\', '/', base_path()), addslashes(base_path())] as $folder) {
            $this->assertStringNotContainsString($folder, $html);
            $this->assertStringNotContainsString($folder, $props);
        }

        $this->assertSame('* * * * * cd /path-to-your-site && php artisan schedule:run >> /dev/null 2>&1', $page->viewData('page')['props']['cron']);
    }

    #[Test]
    public function the_reason_a_change_failed_does_not_show_the_sites_folder()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        Event::listen(EntrySaving::class, function () {
            throw new RuntimeException(
                'file_put_contents('.base_path('content/collections/products/boots.md').'): Failed to open stream: Permission denied, '
                .'see '.str_replace('\\', '/', base_path()).'/storage/logs.'
            );
        });

        $this->later();
        Applier::applyDue();

        $this->assertSame(
            'file_put_contents(content/collections/products/boots.md): Failed to open stream: Permission denied, see storage/logs.',
            Changes::all()->sole()->error,
        );
    }
}
