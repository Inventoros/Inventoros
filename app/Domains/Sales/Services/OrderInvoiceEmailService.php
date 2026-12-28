<?php

declare(strict_types=1);

namespace App\Domains\Sales\Services;

use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Documents\Services\DocumentEmailThrottle;
use App\Domains\Documents\Services\DocumentRecipients;
use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Mail\OrderInvoiceEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails an order's invoice to the customer: makes sure the invoice has its
 * number, queues the email with the invoice PDF attached, stamps when it was
 * queued and to whom, and records the send in the activity log.
 * invoice_sent_at is stamped when the email is actually delivered
 * (DocumentEmailDelivered). Re-sending is
 * allowed; each send updates the stamp and adds a log entry.
 */
class OrderInvoiceEmailService
{
    public function __construct(private readonly OrderInvoiceNumberService $invoiceNumbers) {}

    /**
     * @param  string|null  $to  Recipient override; defaults to the order's customer email.
     * @param  array<int, string>  $cc
     *
     * @throws DocumentEmailException when there is no valid recipient
     */
    public function send(
        Order $order,
        User $actor,
        ?string $to = null,
        array $cc = [],
        ?string $message = null,
    ): Order {
        $order->loadMissing('customer');

        $recipient = DocumentRecipients::primary(
            $to,
            $order->customer_email ?: $order->customer?->email,
            "Order #{$order->order_number} has no customer email address. Add one to the order, or enter a recipient, before emailing the invoice."
        );
        $cc = DocumentRecipients::cc($cc, $recipient);
        $message = DocumentRecipients::message($message);

        DocumentEmailThrottle::hit($actor, 'invoice');

        // Numbering is idempotent and happens once, outside the send: the
        // invoice keeps its number even if this particular send fails.
        $invoiceNumber = $this->invoiceNumbers->ensureAssigned($order);

        $sentAt = now();

        // The PDF lists payments only for a sender who may see them, so the
        // email cannot be used to read payment data the app otherwise hides.
        $showPayments = PaymentVisibility::allows($actor);

        try {
            // Queue push last, so a failure to queue rolls back the stamp and the log.
            DB::transaction(function () use ($order, $actor, $recipient, $cc, $message, $sentAt, $invoiceNumber, $showPayments) {
                $order->invoice_queued_at = $sentAt;
                $order->invoice_sent_to = $recipient;
                $order->save();

                DocumentRecipients::logSend(
                    $order,
                    $actor,
                    'invoice_emailed',
                    "Emailed invoice {$invoiceNumber} for order #{$order->order_number} to {$recipient}",
                    $recipient,
                    $cc,
                    $sentAt,
                );

                Mail::to($recipient)->cc($cc)->queue(new OrderInvoiceEmail($order, $message, $showPayments));
            });
        } catch (Throwable $e) {
            $order->refresh();

            throw $e;
        }

        return $order;
    }
}
