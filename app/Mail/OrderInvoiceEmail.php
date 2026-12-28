<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domains\Documents\Services\DocumentPdfService;
use App\Domains\Sales\Models\Order;
use App\Mail\Concerns\AppliesOrganizationMailConfig;
use App\Mail\Concerns\RetriesQueuedDelivery;
use App\Mail\Concerns\UsesOrganizationBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sends an order's invoice to the customer with the invoice PDF attached.
 *
 * The PDF is rendered in build(), in the queue worker, by the same service
 * the invoice download route uses. It never carries payment references, and
 * lists payments only when the sender may see them.
 */
class OrderInvoiceEmail extends Mailable
{
    use AppliesOrganizationMailConfig, Queueable, RetriesQueuedDelivery, SerializesModels, UsesOrganizationBranding;

    /**
     * Carries the organization id for the mail-config and branding concerns.
     *
     * @var array{organization_id: int}
     */
    public array $data;

    /**
     * Whether the PDF lists payments, amount paid and balance due: decided
     * from the sender's view_payments when the email is queued, and carried
     * as a plain boolean so the queued mail holds no user. Declared with a
     * default so an email queued before this property existed renders
     * without payments.
     */
    public bool $showPayments = false;

    public function __construct(public Order $order, public ?string $customMessage = null, bool $showPayments = false)
    {
        $this->data = ['organization_id' => (int) $order->organization_id];
        $this->showPayments = $showPayments;
    }

    /**
     * @return $this
     */
    public function build()
    {
        $this->applyOrganizationMailConfig();

        $branding = $this->organizationBranding();
        $pdfs = app(DocumentPdfService::class);

        // Rendering the PDF assigns the invoice number if it somehow has none.
        // The customer reads it, so the staff-entered payment references are
        // left off, as on the customer portal copy.
        $pdf = $pdfs->orderInvoice($this->order, forCustomerPortal: true, showPayments: $this->showPayments);
        $order = $this->order->loadMissing('items');

        if ($branding['brandEmail']) {
            $this->replyTo($branding['brandEmail'], $branding['brandName']);
        }

        return $this->subject("Invoice {$order->invoice_number} from {$branding['brandName']}")
            ->view('emails.order-invoice')
            ->text('emails.text.order-invoice')
            ->with($branding + [
                'emailType' => 'order_invoice',
                'transactional' => true,
            ])
            ->attachData($pdf->output(), $pdfs->orderInvoiceFilename($order), ['mime' => 'application/pdf']);
    }
}
