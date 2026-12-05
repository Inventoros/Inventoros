<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Compatibility\ClassNames;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\ReportDataService;
use App\Services\Plugins\PluginPermissionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Everything written against 2.x class names keeps working: plugins, stored
 * rows and queued jobs. The imports above are deliberately the 2.x names.
 */
final class ClassNamesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function movedClasses(): iterable
    {
        foreach (require dirname(__DIR__, 3).'/app/Compatibility/class-names.php' as $current => $previous) {
            yield $previous => [$current, $previous];
        }
    }

    /**
     * @param  class-string  $current
     * @param  class-string  $previous
     */
    #[DataProvider('movedClasses')]
    public function test_the_2x_name_is_the_same_class(string $current, string $previous): void
    {
        $this->assertTrue(class_exists($previous) || interface_exists($previous) || trait_exists($previous), "{$previous} does not resolve");
        $this->assertSame($current, (new \ReflectionClass($previous))->getName());
    }

    public function test_no_2x_name_is_listed_twice_or_still_has_a_file(): void
    {
        $previous = array_values(ClassNames::all());
        $this->assertSame($previous, array_values(array_unique($previous)));

        foreach ($previous as $class) {
            $this->assertFileDoesNotExist(app_path(str_replace('\\', '/', substr($class, 4)).'.php'));
        }
    }

    public function test_a_2x_name_is_known_before_anything_asks_for_it(): void
    {
        // PHP does not autoload for type hints, instanceof or catch. In a
        // fresh process nothing but the domain class has been loaded.
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $order = new App\Domains\Sales\Models\Order;
            echo (fn (App\Models\Order\Order $o): bool => $o instanceof App\Models\Order\Order)($order) ? 'hint ' : '';
            try {
                throw new App\Domains\Stock\Exceptions\InsufficientStockException('none');
            } catch (App\Exceptions\InsufficientStockException) {
                echo 'catch';
            }
            PHP;

        $result = Process::path(base_path())->run([PHP_BINARY, '-r', $script]);

        $this->assertSame('hint catch', trim($result->output()), $result->errorOutput());
    }

    /**
     * The in-app update from 2.x, on a host without proc_open: the old
     * updater swaps the files and rebuilds the caches in its own process,
     * which boots the new bootstrap/app.php with 2.x's class map still
     * loaded. That map points each 2.x name at a file the update deleted.
     */
    public function test_a_2x_class_map_left_in_memory_does_not_win(): void
    {
        $script = <<<'PHP'
            require 'vendor/composer/ClassLoader.php';
            $loader = new Composer\Autoload\ClassLoader(getcwd().'/vendor');
            foreach (require 'vendor/composer/autoload_psr4.php' as $prefix => $paths) {
                $loader->setPsr4($prefix, $paths);
            }
            $loader->addClassMap(require 'vendor/composer/autoload_classmap.php');
            $loader->addClassMap([
                'App\Services\PluginUIService' => getcwd().'/app/Services/PluginUIService.php',
                'App\Models\Order\Order' => getcwd().'/app/Models/Order/Order.php',
            ]);
            $loader->register();
            // The files 2.x loads: all but the 3.0 compatibility loader.
            foreach (require 'vendor/composer/autoload_files.php' as $file) {
                if (! str_ends_with(str_replace('\\', '/', $file), 'app/Compatibility/register.php')) {
                    require_once $file;
                }
            }
            set_error_handler(function (int $level, string $message): bool {
                echo "error: {$message}\n";
                return true;
            });

            require 'bootstrap/app.php';

            echo class_exists('App\Services\PluginUIService') ? 'service ' : '';
            echo is_a('App\Models\Order\Order', 'App\Domains\Sales\Models\Order', true) ? 'model' : '';
            PHP;

        $result = Process::path(base_path())->run([PHP_BINARY, '-r', $script]);

        $this->assertSame('service model', trim($result->output()), $result->errorOutput());
    }

    public function test_the_container_treats_both_names_as_one_binding(): void
    {
        $this->assertSame(
            app(PluginPermissionRegistry::class),
            app(ClassNames::current(PluginPermissionRegistry::class)),
        );

        // A plugin replacing a core service replaces the one the core uses.
        $replacement = new class extends ReportDataService {};
        app()->instance(ReportDataService::class, $replacement);
        $this->assertSame($replacement, app(ClassNames::current(ReportDataService::class)));

        app()->bind(ReportDataService::class, fn () => new class extends ReportDataService {});
        $this->assertNotSame($replacement, app(ClassNames::current(ReportDataService::class)));
        $this->assertTrue(app()->bound(ClassNames::current(ReportDataService::class)));

        app()->extend(ReportDataService::class, fn () => $replacement);
        $this->assertSame($replacement, app(ClassNames::current(ReportDataService::class)));
    }

    public function test_model_events_are_heard_under_the_2x_name(): void
    {
        $heard = [];
        Event::listen('eloquent.created: '.Organization::class, function () use (&$heard) {
            $heard[] = 'string';
        });
        Event::listen(['eloquent.created: '.Organization::class], function () use (&$heard) {
            $heard[] = 'array';
        });

        $this->organization();

        $this->assertSame(['string', 'array'], $heard);
    }

    public function test_stored_class_names_stay_the_2x_ones(): void
    {
        $this->assertSame('App\Models\Order\Order', (new Order)->getMorphClass());
        $this->assertSame(User::class, (new User)->getMorphClass());

        $organization = $this->organization();
        $user = User::factory()->create(['organization_id' => $organization->id]);
        $product = Product::factory()->create(['organization_id' => $organization->id, 'stock' => 5]);
        $this->actingAs($user);

        ActivityLog::log('updated', $product, 'A change');
        StockAdjustment::adjust($product, 1, 'correction', 'test', null, $product);
        $token = $user->createToken('test')->accessToken;

        $this->assertSame('App\Models\Inventory\Product', DB::table('activity_logs')->latest('id')->where('subject_id', $product->id)->where('description', 'A change')->value('subject_type'));
        $this->assertSame('App\Models\Inventory\Product', DB::table('stock_adjustments')->latest('id')->value('reference_type'));
        $this->assertSame('App\Models\User', DB::table('personal_access_tokens')->where('id', $token->id)->value('tokenable_type'));

        // Read back by a plugin that compares with its import, and as a relation.
        $this->assertTrue(ActivityLog::where('subject_type', Product::class)->where('description', 'A change')->exists());
        $this->assertTrue(ActivityLog::where('description', 'A change')->firstOrFail()->subject->is($product));
    }

    public function test_global_scopes_did_not_move(): void
    {
        // withoutGlobalScope(OrganizationScope::class) looks the scope up by
        // its name as text, so a moved scope would silently stay on.
        foreach (array_keys(ClassNames::all()) as $class) {
            $this->assertFalse(is_subclass_of($class, \Illuminate\Database\Eloquent\Scope::class), $class);
        }

        $this->assertArrayHasKey(\App\Models\Scopes\OrganizationScope::class, (new Product)->getGlobalScopes());
    }

    public function test_no_moved_model_stores_its_new_name(): void
    {
        foreach (ClassNames::all() as $current => $previous) {
            if (! is_subclass_of($current, Model::class) || (new \ReflectionClass($current))->isAbstract()) {
                continue;
            }

            $this->assertSame($previous, (new $current)->getMorphClass());
        }
    }

    public function test_names_kept_as_text_did_not_move(): void
    {
        // The queue stores jobs, mails and notifications by name, and Laravel's
        // fakes compare them by name.
        foreach (ClassNames::all() as $previous) {
            $this->assertDoesNotMatchRegularExpression('/^App\\\\(Jobs|Mail|Notifications|Http|GraphQL|Mcp|Console|Providers)\\\\/', $previous);
        }
    }

    public function test_queued_jobs_name_models_the_way_2x_does(): void
    {
        $organization = $this->organization();
        $user = User::factory()->create(['organization_id' => $organization->id]);
        $customer = \App\Models\Customer::create(['organization_id' => $organization->id, 'name' => 'Bo', 'email' => 'bo@example.com']);

        $job = new \Tests\Feature\Architecture\Fixtures\JobWithModels($user, $customer);
        $payload = serialize($job);

        // Models are named the way 2.x names them, and read back.
        $this->assertStringContainsString('App\Models\Customer', $payload);
        $this->assertStringNotContainsString('App\Domains', $payload);
        $this->assertTrue(unserialize($payload)->customer->is($customer));

        $this->assertStringNotContainsString('App\Domains', serialize(new \App\Jobs\SyncExchangeRatesJob([$organization->id])));

        $enum = unserialize('E:38:"App\Enums\OrderApprovalStatus:APPROVED";');
        $this->assertSame(\App\Enums\OrderApprovalStatus::APPROVED, $enum);
    }

    public function test_policies_and_factories_answer_to_both_names(): void
    {
        $this->assertNotNull(Gate::getPolicyFor(Product::class));
        $this->assertSame(
            Gate::getPolicyFor(Product::class)::class,
            Gate::getPolicyFor(ClassNames::current(Product::class))::class,
        );
        Gate::policy(Product::class, \App\Policies\CustomerPolicy::class);
        $this->assertInstanceOf(\App\Policies\CustomerPolicy::class, Gate::getPolicyFor(new Product));
        $this->assertSame('Database\Factories\UserFactory', User::factory()::class);
    }

    public function test_a_core_hook_can_be_removed_by_its_2x_name(): void
    {
        $registered = fn (): array => array_values(array_filter(
            array_merge(...array_values(app('hooks')->getActions()['stock_adjusted'] ?? [[]])),
            fn ($callback) => is_array($callback) && ClassNames::previous($callback[0]) === \App\Listeners\BackorderReconcileSubscriber::class,
        ));

        // Core registers it under its current name.
        $this->assertCount(1, $registered());

        remove_action('stock_adjusted', [\App\Listeners\BackorderReconcileSubscriber::class, 'onStockAdjusted']);
        $this->assertCount(0, $registered());

        \App\Listeners\BackorderReconcileSubscriber::subscribe();
        remove_action('stock_adjusted', 'App\Listeners\BackorderReconcileSubscriber::onStockAdjusted');
        $this->assertCount(0, $registered());
    }

    public function test_events_can_be_forgotten_and_checked_under_the_2x_name(): void
    {
        $event = 'eloquent.created: '.Organization::class;
        Event::listen($event, fn () => null);

        $this->assertTrue(Event::hasListeners($event));
        $this->assertTrue(Event::hasListeners('eloquent.created: '.ClassNames::current(Organization::class)));

        Event::forget($event);
        $this->assertFalse(Event::hasListeners('eloquent.created: '.ClassNames::current(Organization::class)));
    }

    public function test_a_wildcard_on_a_2x_namespace_still_matches(): void
    {
        $heard = [];
        Event::listen('eloquent.created: App\Models\Auth\*', function (string $event) use (&$heard) {
            $heard[] = $event;
        });
        Event::listen('eloquent.created: '.ClassNames::current(Organization::class).'*', function () use (&$heard) {
            $heard[] = 'current';
        });

        $this->assertTrue(Event::hasListeners('eloquent.created: '.Organization::class));
        $this->organization();

        $this->assertContains('eloquent.created: '.ClassNames::current(Organization::class), $heard);
        $this->assertContains('current', $heard);
    }

    public function test_the_container_unsets_and_defers_under_the_2x_name(): void
    {
        $replacement = new class extends ReportDataService {};
        app()->instance(ReportDataService::class, $replacement);
        unset(app()[ReportDataService::class]);
        $this->assertNotSame($replacement, app(ClassNames::current(ReportDataService::class)));

        // A plugin's deferred provider that names a core service the 2.x way.
        app()->forgetInstance(ReportDataService::class);
        app()->addDeferredServices([ReportDataService::class => DeferredReportDataProvider::class]);

        $this->assertTrue(app()->isDeferredService(ClassNames::current(ReportDataService::class)));
        $this->assertInstanceOf(DeferredReportDataService::class, app(ClassNames::current(ReportDataService::class)));
        $this->assertInstanceOf(DeferredReportDataService::class, app(ReportDataService::class));
    }

    private function organization(): Organization
    {
        return Organization::create(['name' => 'Names', 'email' => 'names@example.com', 'currency' => 'USD', 'timezone' => 'UTC']);
    }
}

/**
 * A plugin's deferred provider, written against 2.x names.
 */
final class DeferredReportDataProvider extends \Illuminate\Support\ServiceProvider implements \Illuminate\Contracts\Support\DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton(ReportDataService::class, fn () => new DeferredReportDataService);
    }

    public function provides(): array
    {
        return [ReportDataService::class];
    }
}

final class DeferredReportDataService extends ReportDataService {}
