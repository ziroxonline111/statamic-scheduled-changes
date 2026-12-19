<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use KareliaLabs\ScheduledChanges\Changes;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * With revisions on (Statamic Pro), saving makes a working copy. A save with
 * a time schedules the change instead, and applying it adds a revision.
 */
class RevisionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'statamic.revisions.enabled' => true,
            'statamic.revisions.path' => storage_path('framework/testing/scheduled-changes-revisions'),
        ]);
        File::deleteDirectory(config('statamic.revisions.path'));

        Collection::find('products')->revisionsEnabled(true)->save();

        $this->product();
        $this->role('writer', ['view products entries', 'edit products entries']);
        $this->role('publisher', ['view products entries', 'edit products entries', 'publish products entries']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('statamic.revisions.path'));

        parent::tearDown();
    }

    #[Test]
    public function a_save_with_a_time_makes_no_working_copy_and_leaves_the_entry_alone()
    {
        $entry = Entry::find('boots');
        $file = $this->file($entry);

        $this->save($this->super(), $entry, ['price' => 99], $this->inAnHour())->assertOk()->assertJsonPath('data.values.price', 120);

        $this->assertFalse(Entry::find('boots')->hasWorkingCopy());
        $this->assertSame($file, $this->file($entry));
        $this->assertSame(['data' => ['price' => 99]], Changes::all()->sole()->changes);
    }

    #[Test]
    public function applying_the_change_adds_a_revision()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $entry = Entry::find('boots');
        $this->assertSame(99, $entry->get('price'));

        $revision = $entry->latestRevision();
        $this->assertSame('publish', $revision->action());
        $this->assertSame('Scheduled change', $revision->message());
        $this->assertSame(99, $revision->attributes()['data']['price']);
    }

    #[Test]
    public function a_working_copy_keeps_its_own_edits_and_takes_the_change_elsewhere()
    {
        $super = $this->super();

        $this->save($super, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        // A draft started after the change was scheduled.
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $this->save($super, Entry::find('boots'), ['title' => 'Hiking boots, new model'])->assertOk();
        $this->assertTrue(Entry::find('boots')->hasWorkingCopy());

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $live = Entry::find('boots');
        $this->assertSame(99, $live->get('price'));
        $this->assertSame('Hiking boots', $live->get('title'));

        $draft = $live->workingCopy()->attributes()['data'];
        $this->assertSame('Hiking boots, new model', $draft['title']);
        $this->assertSame(99, $draft['price']);
    }

    #[Test]
    public function a_working_copy_can_be_scheduled_as_it_is()
    {
        $super = $this->super();

        $this->save($super, Entry::find('boots'), ['price' => 99])->assertOk();
        $this->assertTrue(Entry::find('boots')->hasWorkingCopy());

        // Nothing else is changed: the working copy is what goes live.
        $this->save($super, Entry::find('boots'), [], $this->inAnHour())->assertOk()->assertJsonPath('data.values.price', 99);

        $this->assertSame(['data' => ['price' => 99]], Changes::all()->sole()->changes);
        $this->assertSame(120, Entry::find('boots')->get('price'));

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots')->get('price'));
        // Its content went live with the change, so there is nothing left to publish.
        $this->assertFalse(Entry::find('boots')->hasWorkingCopy());
    }

    #[Test]
    public function scheduling_needs_the_right_to_publish()
    {
        $payload = $this->form($this->super(), Entry::find('boots'), ['price' => 99], $this->inAnHour());

        $this->fresh()->actingAs($this->user('writer@example.com', ['writer']))
            ->patchJson($this->cp('collections/products/entries/boots'), $payload)
            ->assertForbidden();

        $this->fresh()->actingAs($this->user('publisher@example.com', ['publisher']))
            ->patchJson($this->cp('collections/products/entries/boots'), $payload)
            ->assertOk();

        $this->assertCount(1, Changes::all());
    }
}
