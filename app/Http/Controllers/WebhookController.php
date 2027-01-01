<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Notifications\Models\Webhook;
use App\Domains\Notifications\Models\WebhookDelivery;
use App\Domains\Notifications\Services\WebhookService;
use App\Http\Requests\Webhook\StoreWebhookRequest;
use App\Http\Requests\Webhook\UpdateWebhookRequest;
use App\Jobs\WebhookDeliveryJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Controller for managing webhook configurations.
 *
 * Handles CRUD operations for webhooks, including:
 * - Listing webhooks for an organization
 * - Creating, updating, and deleting webhooks
 * - Regenerating webhook secrets
 * - Sending test webhook deliveries
 * - Retrying failed webhook deliveries
 */
class WebhookController extends Controller
{
    /**
     * Display a listing of webhooks for the organization.
     */
    public function index(): Response
    {
        if (! auth()->user()->hasPermission('manage_organization')) {
            abort(403);
        }

        $webhooks = Webhook::forOrganization(auth()->user()->organization_id)
            ->with('creator')
            ->withCount('deliveries')
            ->latest()
            ->get();

        return Inertia::render('Settings/Webhooks/Index', [
            'webhooks' => $webhooks,
            'availableEvents' => WebhookService::availableEvents(),
            'eventGroups' => WebhookService::eventGroups(),
        ]);
    }

    /**
     * Store a newly created webhook.
     *
     * @param  Request  $request
     */
    public function store(StoreWebhookRequest $request): RedirectResponse
    {
        if (! auth()->user()->hasPermission('manage_organization')) {
            abort(403);
        }

        $validated = $request->validated();

        $validated['organization_id'] = auth()->user()->organization_id;
        $validated['created_by'] = auth()->id();

        $webhook = Webhook::create($validated);

        // Hand the plaintext signing secret back exactly once so the receiver
        // can be configured. It is $hidden from serialization everywhere else.
        return redirect()->route('webhooks.index')
            ->with('success', __('Webhook created successfully'))
            ->with('newWebhookSecret', $webhook->secret);
    }

    /**
     * Display the specified webhook with delivery logs.
     */
    public function show(Webhook $webhook): Response
    {
        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        $webhook->load('creator');
        $deliveries = $webhook->deliveries()
            ->latest()
            ->paginate(20);

        return Inertia::render('Settings/Webhooks/Show', [
            'webhook' => $webhook,
            'deliveries' => $deliveries,
            'availableEvents' => WebhookService::availableEvents(),
            'eventGroups' => WebhookService::eventGroups(),
        ]);
    }

    /**
     * Update the specified webhook.
     *
     * @param  Request  $request
     */
    public function update(UpdateWebhookRequest $request, Webhook $webhook): RedirectResponse
    {
        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        $validated = $request->validated();

        $webhook->update($validated);

        return redirect()->route('webhooks.show', $webhook)->with('success', __('Webhook updated successfully'));
    }

    /**
     * Remove the specified webhook.
     */
    public function destroy(Webhook $webhook): RedirectResponse
    {
        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        $webhook->delete();

        return redirect()->route('webhooks.index')->with('success', __('Webhook deleted successfully'));
    }

    /**
     * Regenerate the webhook secret.
     */
    public function regenerateSecret(Webhook $webhook): RedirectResponse
    {
        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        $secret = $webhook->rotateSecret();

        // Reveal the rotated secret exactly once so the receiver can be updated.
        return redirect()->route('webhooks.show', $webhook)
            ->with('success', __('Secret regenerated'))
            ->with('newWebhookSecret', $secret);
    }

    /**
     * Send a test webhook delivery.
     */
    public function test(Webhook $webhook): RedirectResponse
    {
        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        // A turned-off webhook's delivery fails without a request being sent.
        if (! $webhook->is_active) {
            return redirect()->route('webhooks.show', $webhook)->with('error', __('Turn the webhook on to send a test delivery.'));
        }

        $testEvent = $webhook->events[0] ?? 'test';

        // Only the webhook being tested: the organization's other endpoints
        // would otherwise receive a validly signed fake event.
        WebhookService::dispatchTo($webhook, $testEvent, [
            'test' => true,
            'message' => 'This is a test webhook delivery',
            'timestamp' => now()->toIso8601String(),
        ]);

        return redirect()->route('webhooks.show', $webhook)->with('success', __('Test webhook dispatched'));
    }

    /**
     * Retry a failed webhook delivery.
     */
    public function retryDelivery(WebhookDelivery $delivery): RedirectResponse
    {
        $webhook = $delivery->webhook;

        if (! auth()->user()->hasPermission('manage_organization') ||
            $webhook->organization_id !== auth()->user()->organization_id) {
            abort(403);
        }

        // A turned-off webhook's delivery fails again without a request.
        if (! $webhook->is_active) {
            return redirect()->back()->with('error', __('Turn the webhook on to retry its deliveries.'));
        }

        // Only from failed, and in one statement: a second click (or a
        // delivery still being tried) must not queue the same payload twice.
        $attempts = $delivery->attempts;
        $claimed = WebhookDelivery::whereKey($delivery->id)
            ->where('status', WebhookDelivery::STATUS_FAILED)
            ->update(['status' => WebhookDelivery::STATUS_PENDING, 'attempts' => 0]);

        if ($claimed === 0) {
            return redirect()->back()->with('error', __('Only a failed delivery can be retried.'));
        }

        try {
            WebhookDeliveryJob::dispatch($delivery->refresh());
        } catch (Throwable $e) {
            // On the sync queue the job ran here and recorded its own outcome
            // (the endpoint's answer): that is not a queue failure.
            if (WebhookDelivery::whereKey($delivery->id)->value('status') !== WebhookDelivery::STATUS_PENDING) {
                return redirect()->back()->with('error', __('The retry was sent, but the endpoint did not accept it. See the delivery for its answer.'));
            }

            // The queue refused the job: put the delivery back to failed so
            // it can be retried again, instead of leaving it pending forever.
            report($e);
            WebhookDelivery::whereKey($delivery->id)
                ->where('status', WebhookDelivery::STATUS_PENDING)
                ->update(['status' => WebhookDelivery::STATUS_FAILED, 'attempts' => $attempts]);

            return redirect()->back()->with('error', __('The retry could not be queued. Try again in a moment.'));
        }

        return redirect()->back()->with('success', __('Delivery retry queued'));
    }
}
