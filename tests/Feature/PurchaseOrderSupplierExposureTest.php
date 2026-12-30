<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Documents\Services\DocumentPdfService;
use App\Mail\PurchaseOrderEmail;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\GetPurchaseOrderTool;
use App\Mcp\Tools\SendPurchaseOrderTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A purchase order names its supplier, but the supplier's details (contact,
 * address, terms, notes, rating, metadata) stay behind view_suppliers on
 * the purchase order pages, REST, GraphQL and MCP. The supplier email is
 * also shown to users who may send the purchase order (edit_purchase_orders),
 * because the send dialog starts from it.
 */
final class PurchaseOrderSupplierExposureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'SUPPLIER-TERMS-SECRET', 'SUPPLIER-NOTES-SECRET', 'SUPPLIER-META-SECRET', 'SUPPLIER-PHONE-SECRET',
        'SUPPLIER-CONTACT-SECRET', 'SUPPLIER-STREET-SECRET', 'supplier-site-secret.example',
    ];

    private const EMAIL = 'supplier-secret@example.test';

    private Organization $org;

    private Supplier $supplier;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->org = Organization::create(['name' => 'Buyer', 'email' => 'buyer@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->supplier = Supplier::create([
            'organization_id' => $this->org->id, 'name' => 'Acme Supply', 'code' => 'ACME', 'currency' => 'USD',
            'contact_name' => 'SUPPLIER-CONTACT-SECRET', 'email' => self::EMAIL, 'phone' => 'SUPPLIER-PHONE-SECRET',
            'address' => 'SUPPLIER-STREET-SECRET', 'website' => 'https://supplier-site-secret.example',
            'payment_terms' => 'SUPPLIER-TERMS-SECRET', 'notes' => 'SUPPLIER-NOTES-SECRET',
            'metadata' => ['secret' => 'SUPPLIER-META-SECRET'], 'rating' => 5, 'is_active' => true,
        ]);
        $product = Product::create([
            'organization_id' => $this->org->id, 'sku' => 'PO-EXP-1', 'name' => 'Widget', 'price' => 10,
            'currency' => 'USD', 'stock' => 5, 'is_active' => true,
        ]);
        $this->po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $this->supplier->id, 'po_number' => 'PO-EXP-1',
            'status' => 'sent', 'order_date' => now()->toDateString(),
            'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
        ]);
        $this->po->items()->create([
            'product_id' => $product->id, 'product_name' => 'Widget', 'quantity_ordered' => 1,
            'quantity_received' => 0, 'unit_cost' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
        ]);
    }

    /** @param array<int, string> $permissions */
    private function memberWith(array $permissions, string $slug): User
    {
        $user = User::create([
            'name' => 'U '.$slug, 'email' => $slug.'@buyer.test', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'member',
        ]);
        $role = Role::create([
            'name' => ucfirst($slug), 'slug' => $slug, 'is_system' => false,
            'organization_id' => $this->org->id, 'permissions' => $permissions,
        ]);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function assertNoSupplierDetails(TestResponse $response, bool $emailAllowed = false): void
    {
        foreach (self::SECRETS as $secret) {
            $response->assertDontSee($secret, false);
        }
        if (! $emailAllowed) {
            $response->assertDontSee(self::EMAIL, false);
        }
    }

    // ---- Web --------------------------------------------------------------

    public function test_pages_name_the_supplier_without_its_details_for_a_receiver(): void
    {
        // The Warehouse Staff shape: purchase orders and receiving, no suppliers.
        $receiver = $this->memberWith(['view_purchase_orders', 'receive_purchase_orders'], 'receiver');
        $this->actingAs($receiver);

        $index = $this->get(route('purchase-orders.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrders.data.0.supplier.name', 'Acme Supply')
                ->missing('purchaseOrders.data.0.supplier.notes')
                ->missing('purchaseOrders.data.0.supplier.email'));
        $this->assertNoSupplierDetails($index);

        $show = $this->get(route('purchase-orders.show', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.supplier.id', $this->supplier->id)
                ->where('purchaseOrder.supplier.name', 'Acme Supply')
                ->where('purchaseOrder.supplier.currency', 'USD')
                ->missing('purchaseOrder.supplier.payment_terms')
                ->missing('purchaseOrder.supplier.notes')
                ->missing('purchaseOrder.supplier.rating')
                ->missing('purchaseOrder.supplier.metadata')
                ->missing('purchaseOrder.supplier.email'));
        $this->assertNoSupplierDetails($show);

        $receive = $this->get(route('purchase-orders.receive', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.supplier.name', 'Acme Supply')
                ->missing('purchaseOrder.supplier.notes'));
        $this->assertNoSupplierDetails($receive);
    }

    public function test_the_show_page_keeps_the_email_for_users_who_may_send_the_purchase_order(): void
    {
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'sender');

        $show = $this->actingAs($sender)->get(route('purchase-orders.show', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.supplier.email', self::EMAIL)
                ->missing('purchaseOrder.supplier.notes')
                ->missing('purchaseOrder.supplier.payment_terms'));
        $this->assertNoSupplierDetails($show, emailAllowed: true);
    }

    public function test_pages_keep_supplier_details_with_view_suppliers(): void
    {
        $buyer = $this->memberWith(['view_purchase_orders', 'view_suppliers'], 'buyer');

        $this->actingAs($buyer)->get(route('purchase-orders.show', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.supplier.notes', 'SUPPLIER-NOTES-SECRET')
                ->where('purchaseOrder.supplier.email', self::EMAIL));
    }

    public function test_the_form_supplier_lists_leave_out_payment_terms(): void
    {
        $draft = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $this->supplier->id, 'po_number' => 'PO-EXP-2',
            'status' => 'draft', 'order_date' => now()->toDateString(),
            'subtotal' => 0, 'tax' => 0, 'total' => 0, 'currency' => 'USD',
        ]);
        $editor = $this->memberWith(['view_purchase_orders', 'create_purchase_orders', 'edit_purchase_orders', 'view_suppliers'], 'po-editor');
        $this->actingAs($editor);

        $this->get(route('purchase-orders.create'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('suppliers.0.name', 'Acme Supply')
                ->has('suppliers.0.currency')
                ->missing('suppliers.0.payment_terms'));
        $this->get(route('purchase-orders.edit', $draft))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('suppliers.0.name', 'Acme Supply')
                ->missing('suppliers.0.payment_terms'));
    }

    // ---- REST -------------------------------------------------------------

    public function test_rest_names_the_supplier_without_its_details_without_view_suppliers(): void
    {
        Sanctum::actingAs($this->memberWith(['view_purchase_orders'], 'api-viewer'), ['*']);

        $show = $this->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonPath('data.supplier.id', $this->supplier->id)
            ->assertJsonPath('data.supplier.name', 'Acme Supply')
            ->assertJsonMissingPath('data.supplier.notes')
            ->assertJsonMissingPath('data.supplier.payment_terms')
            ->assertJsonMissingPath('data.supplier.email');
        $this->assertNoSupplierDetails($show);

        $index = $this->getJson('/api/v1/purchase-orders')->assertOk()
            ->assertJsonPath('data.0.supplier.name', 'Acme Supply');
        $this->assertNoSupplierDetails($index);
    }

    public function test_rest_hides_supplier_details_from_a_token_without_view_suppliers(): void
    {
        $user = $this->memberWith(['view_purchase_orders', 'view_suppliers'], 'api-scoped');
        $token = $user->createToken('po-only', ['view_purchase_orders'])->plainTextToken;

        $show = $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonPath('data.supplier.name', 'Acme Supply');
        $this->assertNoSupplierDetails($show);
    }

    public function test_rest_keeps_the_email_for_a_caller_who_may_send_the_purchase_order(): void
    {
        $user = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'api-sender');
        $token = $user->createToken('po-send', ['view_purchase_orders', 'edit_purchase_orders'])->plainTextToken;

        $show = $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonPath('data.supplier.email', self::EMAIL);
        $this->assertNoSupplierDetails($show, emailAllowed: true);
    }

    public function test_rest_keeps_supplier_details_with_view_suppliers(): void
    {
        $user = $this->memberWith(['view_purchase_orders', 'view_suppliers'], 'api-buyer');
        $token = $user->createToken('po-and-suppliers', ['view_purchase_orders', 'view_suppliers'])->plainTextToken;

        $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonPath('data.supplier.notes', 'SUPPLIER-NOTES-SECRET')
            ->assertJsonPath('data.supplier.payment_terms', 'SUPPLIER-TERMS-SECRET');
    }

    // ---- GraphQL ----------------------------------------------------------

    public function test_graphql_purchase_order_supplier_details_need_view_suppliers_on_the_token(): void
    {
        $user = $this->memberWith(['view_purchase_orders', 'view_suppliers'], 'gql-scoped');
        $token = $user->createToken('po-only', ['view_purchase_orders'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/graphql', [
            'query' => "{ purchaseOrder(id: {$this->po->id}) { supplier { id name email notes payment_terms rating } } }",
        ])->assertJsonMissingPath('errors')
            ->assertJsonPath('data.purchaseOrder.supplier.name', 'Acme Supply')
            ->assertJsonPath('data.purchaseOrder.supplier.notes', null)
            ->assertJsonPath('data.purchaseOrder.supplier.payment_terms', null);
        $this->assertNoSupplierDetails($response);
    }

    // ---- MCP --------------------------------------------------------------

    public function test_mcp_purchase_order_leaves_out_the_supplier_email_without_view_suppliers(): void
    {
        InventorosServer::actingAs($this->memberWith(['view_purchase_orders'], 'mcp-viewer'))
            ->tool(GetPurchaseOrderTool::class, ['id' => $this->po->id])
            ->assertOk()
            ->assertSee('Acme Supply')
            ->assertDontSee(self::EMAIL);
    }

    public function test_mcp_purchase_order_keeps_the_supplier_email_for_users_who_may_send_it(): void
    {
        InventorosServer::actingAs($this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'mcp-sender'))
            ->tool(GetPurchaseOrderTool::class, ['id' => $this->po->id])
            ->assertOk()
            ->assertSee(self::EMAIL);
    }

    public function test_mcp_purchase_order_keeps_the_supplier_email_for_users_who_may_view_suppliers(): void
    {
        InventorosServer::actingAs($this->memberWith(['view_purchase_orders', 'view_suppliers'], 'mcp-buyer'))
            ->tool(GetPurchaseOrderTool::class, ['id' => $this->po->id])
            ->assertOk()
            ->assertSee(self::EMAIL);
    }

    // ---- Documents (#524) -------------------------------------------------

    private const CONTACT = ['SUPPLIER-CONTACT-SECRET', 'SUPPLIER-PHONE-SECRET', 'SUPPLIER-STREET-SECRET', self::EMAIL];

    /**
     * Render the purchase order PDF's HTML from the data the app actually
     * hands the view, captured while $render builds the PDF.
     *
     * @param  \Closure(): mixed  $render
     */
    private function renderedPdfHtml(\Closure $render): string
    {
        $captured = null;
        View::composer('pdf.purchase-order-invoice', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $render();

        $this->assertNotNull($captured, 'The purchase order PDF was not rendered.');

        return view('pdf.purchase-order-invoice', $captured)->render();
    }

    private function assertNameOnly(string $html): void
    {
        $this->assertStringContainsString('Acme Supply', $html);
        foreach (self::CONTACT as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_the_pdf_names_the_supplier_without_its_contact_details_without_view_suppliers(): void
    {
        $this->actingAs($this->memberWith(['view_purchase_orders'], 'pdf-viewer'));

        $this->assertNameOnly($this->renderedPdfHtml(
            fn () => $this->get(route('purchase-orders.invoice.preview', $this->po))->assertOk()
        ));
        $this->assertNameOnly($this->renderedPdfHtml(
            fn () => $this->get(route('purchase-orders.invoice.download', $this->po))->assertOk()
        ));
    }

    public function test_the_pdf_keeps_the_contact_details_with_view_suppliers(): void
    {
        $this->actingAs($this->memberWith(['view_purchase_orders', 'view_suppliers'], 'pdf-buyer'));

        $html = $this->renderedPdfHtml(
            fn () => $this->get(route('purchase-orders.invoice.preview', $this->po))->assertOk()
        );
        foreach (self::CONTACT as $secret) {
            $this->assertStringContainsString($secret, $html);
        }
    }

    public function test_the_view_data_defaults_to_the_supplier_name_only(): void
    {
        // A caller that does not say otherwise gets the narrow copy.
        $narrow = view('pdf.purchase-order-invoice', app(DocumentPdfService::class)->purchaseOrderViewData($this->po))->render();
        $this->assertNameOnly($narrow);

        $html = view('pdf.purchase-order-invoice', app(DocumentPdfService::class)->purchaseOrderViewData($this->po, showSupplierContact: true))->render();
        $this->assertStringContainsString('SUPPLIER-PHONE-SECRET', $html);
    }

    public function test_an_emailed_copy_to_another_address_leaves_out_the_contact_details_without_view_suppliers(): void
    {
        Mail::fake();
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'api-mailer');
        $token = $sender->createToken('send', ['view_purchase_orders', 'edit_purchase_orders'])->plainTextToken;

        $this->withToken($token)->postJson("/api/v1/purchase-orders/{$this->po->id}/send", ['to' => 'me@elsewhere.test'])->assertOk();

        $mail = $this->queuedPurchaseOrderEmail();
        $this->assertNameOnly($this->renderedPdfHtml(fn () => $mail->build()));
    }

    public function test_a_cc_on_a_supplier_send_also_gets_the_narrow_copy_without_view_suppliers(): void
    {
        Mail::fake();
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'web-mailer');

        $this->actingAs($sender)->post(route('purchase-orders.send', $this->po), ['cc' => 'web-mailer@buyer.test'])->assertRedirect();

        $mail = $this->queuedPurchaseOrderEmail();
        $this->assertNameOnly($this->renderedPdfHtml(fn () => $mail->build()));
    }

    public function test_the_supplier_alone_gets_the_full_copy(): void
    {
        Mail::fake();
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'plain-mailer');

        $this->actingAs($sender)->post(route('purchase-orders.send', $this->po))->assertRedirect();

        $mail = $this->queuedPurchaseOrderEmail();
        $this->assertStringContainsString('SUPPLIER-PHONE-SECRET', $this->renderedPdfHtml(fn () => $mail->build()));
    }

    public function test_mcp_send_to_the_callers_own_address_leaves_out_the_contact_details(): void
    {
        Mail::fake();
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'mcp-mailer');

        InventorosServer::actingAs($sender)
            ->tool(SendPurchaseOrderTool::class, ['id' => $this->po->id, 'to' => 'mcp-mailer@buyer.test'])
            ->assertOk();

        $mail = $this->queuedPurchaseOrderEmail();
        $this->assertNameOnly($this->renderedPdfHtml(fn () => $mail->build()));
    }

    private function queuedPurchaseOrderEmail(): PurchaseOrderEmail
    {
        $mail = null;
        Mail::assertQueued(PurchaseOrderEmail::class, function (PurchaseOrderEmail $queued) use (&$mail) {
            $mail = $queued;

            return true;
        });

        return $mail;
    }

    public function test_sent_to_needs_the_supplier_email_permission(): void
    {
        $this->po->forceFill(['sent_to' => self::EMAIL, 'sent_at' => now()])->save();
        $receiver = $this->memberWith(['view_purchase_orders'], 'sent-to-viewer');

        $this->actingAs($receiver)->get(route('purchase-orders.show', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('purchaseOrder.sent_to'));
        $this->assertNoSupplierDetails($this->get(route('purchase-orders.index'))->assertOk());

        $token = $receiver->createToken('view', ['view_purchase_orders'])->plainTextToken;
        $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonMissingPath('data.sent_to');
        $this->withToken($token)->getJson('/api/v1/purchase-orders')->assertOk()
            ->assertJsonMissingPath('data.0.sent_to');
        $this->withToken($token)->postJson('/graphql', ['query' => "{ purchaseOrder(id: {$this->po->id}) { sent_to } }"])
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.purchaseOrder.sent_to', null);
    }

    public function test_sent_to_needs_the_permission_on_the_token_too(): void
    {
        $this->po->forceFill(['sent_to' => self::EMAIL, 'sent_at' => now()])->save();
        $user = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders', 'view_suppliers'], 'sent-to-scoped');
        $token = $user->createToken('view', ['view_purchase_orders'])->plainTextToken;

        $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonMissingPath('data.sent_to');
        $this->withToken($token)->postJson('/graphql', ['query' => "{ purchaseOrder(id: {$this->po->id}) { sent_to } }"])
            ->assertJsonPath('data.purchaseOrder.sent_to', null);
    }

    public function test_sent_to_stays_for_users_who_may_send_the_purchase_order(): void
    {
        $this->po->forceFill(['sent_to' => self::EMAIL, 'sent_at' => now()])->save();
        $sender = $this->memberWith(['view_purchase_orders', 'edit_purchase_orders'], 'sent-to-sender');

        $this->actingAs($sender)->get(route('purchase-orders.show', $this->po))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.sent_to', self::EMAIL));

        $token = $sender->createToken('send', ['view_purchase_orders', 'edit_purchase_orders'])->plainTextToken;
        $this->withToken($token)->getJson("/api/v1/purchase-orders/{$this->po->id}")->assertOk()
            ->assertJsonPath('data.sent_to', self::EMAIL);
        $this->withToken($token)->postJson('/graphql', ['query' => "{ purchaseOrder(id: {$this->po->id}) { sent_to } }"])
            ->assertJsonPath('data.purchaseOrder.sent_to', self::EMAIL);
    }
}
