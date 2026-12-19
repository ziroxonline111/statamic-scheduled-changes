<?php

namespace KareliaLabs\ScheduledChanges\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use KareliaLabs\ScheduledChanges\Changes;
use KareliaLabs\ScheduledChanges\ScheduleFieldtype;
use KareliaLabs\ScheduledChanges\ServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(Changes::path());
        File::deleteDirectory($this->blueprintDirectory());
        Blueprint::setDirectory($this->blueprintDirectory());
        Cache::flush();

        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00', 'UTC'));

        $this->products();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(Changes::path());
        File::deleteDirectory($this->blueprintDirectory());
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('statamic.system.track_last_update', true);
    }

    protected function blueprintDirectory(): string
    {
        return storage_path('framework/testing/scheduled-changes-blueprints');
    }

    protected function products(): void
    {
        Collection::make('products')->title('Products')->routes('/products/{slug}')->save();

        Blueprint::make('product')
            ->setNamespace('collections.products')
            ->setContents(['tabs' => [
                'main' => ['sections' => [['fields' => [
                    ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => 'required']],
                    ['handle' => 'price', 'field' => ['type' => 'integer', 'display' => 'Price']],
                    ['handle' => 'description', 'field' => ['type' => 'textarea', 'display' => 'Description']],
                    ['handle' => 'on_sale', 'field' => ['type' => 'toggle', 'display' => 'On sale']],
                ]]]],
                'sidebar' => ['sections' => [['fields' => [
                    ['handle' => 'slug', 'field' => ['type' => 'slug']],
                ]]]],
            ]])
            ->save();
    }

    protected function product(string $id = 'boots', array $data = [], bool $published = true)
    {
        $entry = Entry::make()
            ->collection('products')
            ->id($id)
            ->slug($id)
            ->published($published)
            ->data(array_merge([
                'title' => 'Hiking boots',
                'price' => 120,
                'description' => "Waterproof leather boots.\n",
            ], $data));

        $entry->save();

        return Entry::find($id);
    }

    protected function role(string $handle, array $permissions): void
    {
        Role::make($handle)->title(ucfirst($handle))->permissions(array_merge(['access cp'], $permissions))->save();
    }

    protected function user(string $email, array $roles = [])
    {
        $user = User::make()->email($email);

        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        $user->save();

        return $user;
    }

    protected function super()
    {
        $user = User::make()->email('super@example.com')->makeSuper();
        $user->save();

        return $user;
    }

    protected function cp(string $path): string
    {
        return '/'.trim(config('statamic.cp.route', 'cp'), '/').'/'.ltrim($path, '/');
    }

    /** The values the entry's edit page puts in the form, as its Save button sends them back. */
    protected function form($user, $entry, array $changes = [], ?string $when = null): array
    {
        $page = $this->fresh()->actingAs($user)
            ->get($this->cp("collections/{$entry->collectionHandle()}/entries/{$entry->id()}"))
            ->assertOk()
            ->viewData('page');

        return array_merge($page['props']['values'], [
            '_blueprint' => $page['props']['blueprint']['handle'],
            '_localized' => $page['props']['localizedFields'],
        ], $changes, [
            ScheduleFieldtype::FIELD => $when,
        ]);
    }

    /** Saves the entry from its edit page, with or without a time. */
    protected function save($user, $entry, array $changes = [], ?string $when = null)
    {
        $payload = $this->form($user, $entry, $changes, $when);

        return $this->fresh()->actingAs($user)->patchJson(
            $this->cp("collections/{$entry->collectionHandle()}/entries/{$entry->id()}"),
            $payload,
        );
    }

    /**
     * Statamic keeps blueprints in its per-request Blink store. A real request starts
     * with an empty one, so each request in a test does too.
     */
    protected function fresh(): static
    {
        $this->app->forgetInstance(\Statamic\Support\Blink::class);
        \Statamic\Facades\Blink::clearResolvedInstance(\Statamic\Support\Blink::class);

        return $this;
    }

    /** The entry as it is written in its file, not as it may be held in memory. */
    protected function file($entry): string
    {
        return File::get($entry->path());
    }

    protected function inAnHour(): string
    {
        return Carbon::now()->addHour()->toIso8601String();
    }
}
