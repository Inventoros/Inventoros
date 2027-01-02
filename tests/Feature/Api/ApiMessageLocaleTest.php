<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\WorkOrder;
use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Messages the REST controllers write themselves come back in the caller's
 * language, as the ones domain services raise already do.
 */
class ApiMessageLocaleTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const LOCALE = 'fr';

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->organization = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->organization);
        $this->admin->forceFill(['notification_preferences' => ['preferences' => ['language' => self::LOCALE]]])->save();
        Sanctum::actingAs($this->admin);
    }

    public function test_another_organizations_record_is_not_found_in_the_users_language(): void
    {
        $webhook = Webhook::create([
            'organization_id' => $this->makeOrganization('Other')->id,
            'name' => 'Theirs', 'url' => 'https://example.com/hook', 'events' => ['order.created'], 'is_active' => true,
        ]);

        $this->getJson("/api/v1/webhooks/{$webhook->id}")
            ->assertNotFound()
            ->assertJsonPath('message', $this->translated('Resource not found'));
    }

    public function test_a_record_label_still_names_the_missing_record(): void
    {
        // Plugin controllers call ensureOwned() with a record label.
        $controller = new class
        {
            use HandlesApiResponses;

            public function check(Request $request, Webhook $webhook): void
            {
                $this->ensureOwned($request, $webhook, 'Invoice');
            }
        };
        $webhook = Webhook::create([
            'organization_id' => $this->makeOrganization('Other')->id,
            'name' => 'Theirs', 'url' => 'https://example.com/hook', 'events' => ['order.created'], 'is_active' => true,
        ]);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->admin);

        foreach (['en' => 'Invoice not found', self::LOCALE => trans(':label not found', ['label' => 'Invoice'], self::LOCALE)] as $locale => $expected) {
            app()->setLocale($locale);

            try {
                $controller->check($request, $webhook);
                $this->fail('A record of another organization was not refused.');
            } catch (HttpResponseException $e) {
                $this->assertSame(404, $e->getResponse()->getStatusCode());
                $this->assertSame($expected, $e->getResponse()->getData(true)['message']);
            }
        }

        $this->assertNotSame('Invoice not found', trans(':label not found', ['label' => 'Invoice'], self::LOCALE));
    }

    public function test_a_missing_permission_is_refused_in_the_users_language(): void
    {
        $member = $this->makeMember($this->organization);
        $member->forceFill(['notification_preferences' => ['preferences' => ['language' => self::LOCALE]]])->save();
        Sanctum::actingAs($member);

        $this->getJson('/api/v1/webhooks')
            ->assertForbidden()
            ->assertJsonPath('message', $this->translated('You do not have the required permissions to perform this action.'));
    }

    public function test_catalog_messages_come_in_the_users_language(): void
    {
        $category = ProductCategory::create(['organization_id' => $this->organization->id, 'name' => 'Tools', 'slug' => 'tools', 'is_active' => true]);

        $this->deleteJson("/api/v1/categories/{$category->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Category deleted successfully'));

        $product = $this->makeProduct($this->organization);

        $this->postJson("/api/v1/products/{$product->id}/batches", ['batch_number' => 'LOT-1', 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('message', $this->translated('This product does not use batch tracking.'))
            ->assertJsonPath('errors.tracking_type.0', $this->translated('This product does not use batch tracking.'));
    }

    public function test_purchasing_messages_come_in_the_users_language(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->organization->id, 'name' => 'Acme Supply', 'is_active' => true]);
        $order = PurchaseOrder::create([
            'organization_id' => $this->organization->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-1',
            'status' => 'sent', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
        ]);

        $this->deleteJson("/api/v1/purchase-orders/{$order->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', $this->translated('Only draft purchase orders can be deleted'));

        $unused = Supplier::create(['organization_id' => $this->organization->id, 'name' => 'Unused Supply', 'is_active' => true]);

        $this->deleteJson("/api/v1/suppliers/{$unused->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Supplier deleted successfully'));
    }

    public function test_sales_messages_come_in_the_users_language(): void
    {
        $customer = Customer::create(['organization_id' => $this->organization->id, 'name' => 'Casey Co']);

        $this->deleteJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Customer deleted successfully'));

        $order = Order::create([
            'organization_id' => $this->organization->id, 'order_number' => 'SO-1', 'status' => 'pending',
            'subtotal' => 100, 'tax' => 0, 'total' => 100, 'currency' => 'USD', 'order_date' => now(),
        ]);

        $this->postJson("/api/v1/orders/{$order->id}/payments", ['amount' => 10, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('message', $this->translated('Payment recorded'));
    }

    public function test_stock_messages_come_in_the_users_language(): void
    {
        $warehouse = Warehouse::create(['organization_id' => $this->organization->id, 'name' => 'Spare', 'code' => 'WH-SPARE', 'is_active' => true, 'is_default' => false]);

        $this->deleteJson("/api/v1/warehouses/{$warehouse->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Warehouse deleted successfully'));

        $location = $this->makeLocation($this->organization);

        $this->deleteJson("/api/v1/locations/{$location->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Location deleted successfully'));
    }

    public function test_work_order_messages_come_in_the_users_language(): void
    {
        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->makeProduct($this->organization)->id,
            'created_by' => $this->admin->id, 'work_order_number' => 'WO-1', 'quantity' => 5, 'status' => 'draft',
        ]);

        $this->postJson("/api/v1/work-orders/{$workOrder->id}/complete")
            ->assertUnprocessable()
            ->assertJsonPath('message', $this->translated('Only in-progress work orders can be completed.'));

        $this->deleteJson("/api/v1/work-orders/{$workOrder->id}")
            ->assertOk()
            ->assertJsonPath('message', $this->translated('Work order deleted successfully'));
    }

    public function test_account_and_token_messages_come_in_the_users_language(): void
    {
        $this->postJson('/api/v1/login', ['email' => $this->admin->email, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', $this->translated('The provided credentials are incorrect.'));

        $this->deleteJson('/api/v1/tokens/999999')
            ->assertNotFound()
            ->assertJsonPath('message', $this->translated('Token not found'));
    }

    public function test_the_rest_controllers_write_no_message_in_english_only(): void
    {
        $untranslated = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Http/Controllers/Api')));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) as $number => $line) {
                // Attributes and comments document the API; they are not answers.
                if (preg_match('/^\s*(#\[|\*|\/\/|\/\*)/', $line) === 1) {
                    continue;
                }

                // A message, a validation error, an abort() reason or a
                // helper argument given as plain text instead of through __().
                if (preg_match("/(?:'message' => |=> \\[|abort\\(\\d+, |, |\\? |: |default => )(['\"])[A-Z][^'\"]* [^'\"]*\\1/", $line, $match) === 1) {
                    $untranslated[] = $file->getFilename().':'.($number + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $untranslated);
    }

    /**
     * The message in the test locale, checked to be a real translation.
     *
     * @param  array<string, mixed>  $replace
     */
    private function translated(string $key, array $replace = []): string
    {
        $message = trans($key, $replace, self::LOCALE);
        $this->assertNotSame(trans($key, $replace, 'en'), $message, "No translation for [{$key}].");

        return $message;
    }
}
