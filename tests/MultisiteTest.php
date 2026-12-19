<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use KareliaLabs\ScheduledChanges\Changes;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Each localization of an entry has changes of its own. A change to the origin
 * reaches the localizations wherever they use the origin's value.
 */
class MultisiteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['statamic.system.multisite' => true]);

        Site::setSites([
            'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => 'http://localhost/'],
            'fi' => ['name' => 'Suomi', 'locale' => 'fi_FI', 'url' => 'http://localhost/fi/'],
        ]);

        Collection::find('products')->sites(['en', 'fi'])->save();

        Entry::make()->collection('products')->locale('en')->id('boots')->slug('boots')->published(true)
            ->data(['title' => 'Hiking boots', 'price' => 120, 'description' => 'Waterproof leather boots.'])
            ->save();

        Entry::make()->collection('products')->locale('fi')->id('boots-fi')->origin('boots')->slug('vaelluskengat')->published(true)
            ->data(['title' => 'Vaelluskengät'])
            ->save();

        $this->role('english', ['access en site', 'view products entries', 'edit products entries']);
    }

    #[Test]
    public function a_change_to_a_localization_only_changes_that_localization()
    {
        $this->save($this->super(), Entry::find('boots-fi'), ['title' => 'Talvikengät'], $this->inAnHour())->assertOk();

        $change = Changes::all()->sole();
        $this->assertSame('fi', $change->site);
        $this->assertSame(['data' => ['title' => 'Talvikengät']], $change->changes);
        $this->assertSame('Vaelluskengät', Entry::find('boots-fi')->get('title'));

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame('Talvikengät', Entry::find('boots-fi')->get('title'));
        $this->assertSame('Hiking boots', Entry::find('boots')->get('title'));
        // The price still comes from the origin.
        $this->assertFalse(Entry::find('boots-fi')->data()->has('price'));
    }

    #[Test]
    public function a_localization_can_start_using_a_value_of_its_own()
    {
        $this->save($this->super(), Entry::find('boots-fi'), ['price' => 135, '_localized' => ['title', 'price']], $this->inAnHour())->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(135, Entry::find('boots-fi')->get('price'));
        $this->assertSame(120, Entry::find('boots')->get('price'));
    }

    #[Test]
    public function a_change_to_the_origin_reaches_localizations_that_use_its_value()
    {
        $this->save($this->super(), Entry::find('boots'), ['price' => 99, 'title' => 'Winter boots'], $this->inAnHour())->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots-fi')->value('price'));
        $this->assertSame('Vaelluskengät', Entry::find('boots-fi')->value('title'));
    }

    #[Test]
    public function the_change_of_someone_with_access_to_one_site_goes_live_there()
    {
        $english = $this->user('en@example.com', ['english']);
        $this->save($english, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->expectsOutputToContain('Applied change')->assertSuccessful();

        $this->assertSame(99, Entry::find('boots')->get('price'));
        $this->assertSame($english->id(), Entry::find('boots')->get('updated_by'));
        $this->assertCount(0, Changes::all());
    }

    #[Test]
    public function the_change_of_someone_who_lost_access_to_its_site_does_not_go_live()
    {
        $english = $this->user('en@example.com', ['english']);
        $this->save($english, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();

        \Statamic\Facades\Role::find('english')->permissions(['access cp', 'view products entries', 'edit products entries'])->save();

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->artisan('scheduled-changes:apply')->assertFailed();

        $this->assertSame(120, Entry::find('boots')->get('price'));
        $this->assertSame(\KareliaLabs\ScheduledChanges\Applier::NOT_ALLOWED, Changes::all()->sole()->error);
    }

    #[Test]
    public function the_list_and_the_actions_follow_site_access()
    {
        $super = $this->super();
        $this->save($super, Entry::find('boots'), ['price' => 99], $this->inAnHour())->assertOk();
        $this->save($super, Entry::find('boots-fi'), ['title' => 'Talvikengät'], $this->inAnHour())->assertOk();

        $english = $this->user('en@example.com', ['english']);

        $this->fresh()->actingAs($english)
            ->getJson($this->cp('scheduled-changes/list'))
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.entry.site', 'English');

        $finnish = Changes::all()->firstWhere('site', 'fi');

        $this->fresh()->actingAs($english)->deleteJson($this->cp("scheduled-changes/{$finnish->id}"))->assertNotFound();

        $payload = $this->form($super, Entry::find('boots-fi'), ['title' => 'Kengät'], $this->inAnHour());
        $this->fresh()->actingAs($english)->patchJson($this->cp('collections/products/entries/boots-fi'), $payload)->assertForbidden();

        $this->assertCount(2, Changes::all());
    }
}
