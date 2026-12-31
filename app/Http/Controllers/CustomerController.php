<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\CustomerContact;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Support\CustomerForm;
use App\Domains\Sales\Support\OrderVisibility;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing customers.
 *
 * Handles CRUD operations for customers including listing,
 * creating, updating, and deleting customer records.
 */
class CustomerController extends Controller
{
    /**
     * Display a listing of customers.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;

        // Counts the orders the user may see, as the customer page lists
        // them: those of their warehouses and those with none.
        $query = Customer::withCount(['orders' => fn ($orders) => app(WarehouseAccessService::class)->scopeOrders($orders, $request->user())])
            ->forOrganization($organizationId)
            ->when($request->input('search'), function ($query, $search) {
                $query->search($search);
            })
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->latest();

        $customers = $query->paginate(config('limits.pagination.default'))->withQueryString();

        return Inertia::render('Customers/Index', [
            'pluginComponents' => plugin_slots('customers.index', ['header', 'footer']),
            'customers' => $customers,
            'filters' => $request->only(['search', 'is_active']),
        ]);
    }

    /**
     * Show the form for creating a new customer.
     */
    public function create(): Response
    {
        return Inertia::render('Customers/Create', [
            'pluginFields' => apply_filters('customer_form_data', [], null, request()),
            'pluginComponents' => plugin_slots('customers.create', ['header', 'before-form', 'business-details', 'after-form']),
        ]);
    }

    /**
     * Store a newly created customer.
     *
     * @param  Request  $request  The incoming HTTP request containing customer data
     * @return RedirectResponse|JsonResponse
     */
    public function store(StoreCustomerRequest $request)
    {
        $validated = CustomerForm::payload($request->validated(), $request);

        $validated['organization_id'] = $request->user()->organization_id;
        $validated['is_active'] = $validated['is_active'] ?? true;

        $customer = Customer::create($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Customer created successfully.',
                'customer' => $customer,
            ], 201);
        }

        return redirect()->route('customers.index')
            ->with('success', __('Customer created successfully.'));
    }

    /**
     * Display the specified customer.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Customer  $customer  The customer to display
     */
    public function show(Request $request, Customer $customer): Response
    {
        if ($customer->organization_id !== $request->user()->organization_id) {
            abort(404);
        }

        // Newest first: the page lists the most recent orders. Only for
        // users who may view orders, only orders of their warehouses (and
        // those with none), and only what the list shows.
        $orders = OrderVisibility::allows($request->user())
            ? $customer->orders()->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $request->user()))
                ->latest('order_date')->latest('id')
                ->get(['id', 'order_number', 'order_date', 'created_at', 'status', 'total', 'currency'])
                ->map(fn (Order $order) => $order->only(['id', 'order_number', 'order_date', 'created_at', 'status', 'total', 'currency']))
            : null;

        // Read without setting the relation: the organization record
        // (approval thresholds, the marketplace account) is not this page's.
        $organization = $customer->organization()->first();
        $portalSignIn = AccountLoginLimiter::forPortal((int) $customer->organization_id);

        return Inertia::render('Customers/Show', [
            'pluginComponents' => plugin_slots('customers.show', ['header', 'actions', 'business-details', 'footer']),
            'customer' => $customer,
            'orders' => $orders,
            'contacts' => $customer->contacts()
                ->orderBy('id')
                ->get()
                ->map(fn (CustomerContact $contact) => [
                    'id' => $contact->id,
                    'name' => $contact->name,
                    'email' => $contact->email,
                    'status' => $contact->status(),
                    'invited_at' => $contact->invited_at?->toIso8601String(),
                    'activated_at' => $contact->activated_at?->toIso8601String(),
                    'last_login_at' => $contact->last_login_at?->toIso8601String(),
                    'revoked_at' => $contact->revoked_at?->toIso8601String(),
                    // Too many wrong portal passwords in the last hour: sign-in
                    // is paused for browsers that have not signed in before.
                    'sign_in_limited' => $contact->revoked_at === null && $portalSignIn->isSpent($contact->email),
                ])
                ->values(),
            'portal' => [
                'enabled' => (bool) $organization?->portal_enabled,
                'canManageContacts' => $request->user()->hasPermission(Permission::EDIT_CUSTOMERS),
                'login_url' => $organization ? route('portal.login', ['organization' => $organization->slug]) : null,
            ],
        ]);
    }

    /**
     * Show the form for editing the specified customer.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Customer  $customer  The customer to edit
     */
    public function edit(Request $request, Customer $customer): Response
    {
        if ($customer->organization_id !== $request->user()->organization_id) {
            abort(404);
        }

        return Inertia::render('Customers/Edit', [
            'customer' => $customer,
            'pluginFields' => apply_filters('customer_form_data', [], $customer, $request),
            'pluginComponents' => plugin_slots('customers.edit', ['header', 'before-form', 'business-details', 'after-form']),
        ]);
    }

    /**
     * Update the specified customer.
     *
     * @param  Request  $request  The incoming HTTP request containing updated customer data
     * @param  Customer  $customer  The customer to update
     * @return RedirectResponse|JsonResponse
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        if ($customer->organization_id !== $request->user()->organization_id) {
            abort(404);
        }

        $validated = CustomerForm::payload($request->validated(), $request, $customer);

        $customer->update($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Customer updated successfully.',
                'customer' => $customer,
            ]);
        }

        return redirect()->route('customers.index')
            ->with('success', __('Customer updated successfully.'));
    }

    /**
     * Remove the specified customer.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Customer  $customer  The customer to delete
     * @return RedirectResponse|JsonResponse
     */
    public function destroy(Request $request, Customer $customer)
    {
        if ($customer->organization_id !== $request->user()->organization_id) {
            abort(404);
        }

        // Check if customer has associated orders
        if ($customer->orders()->count() > 0) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => __('Cannot delete customer with associated orders.'),
                ], 422);
            }

            return redirect()->route('customers.index')
                ->with('error', __('Cannot delete customer with associated orders.'));
        }

        $customer->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Customer deleted successfully.',
            ]);
        }

        return redirect()->route('customers.index')
            ->with('success', __('Customer deleted successfully.'));
    }
}
