<?php

declare(strict_types=1);

namespace App\Domains\Documents\Services;

use App\Domains\Currency\Services\ExchangeRateProviderRegistry;
use App\Domains\Currency\Support\Money;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderInvoiceNumberService;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;

/**
 * Builds the PDF documents the app hands out: purchase orders (for suppliers)
 * and order invoices (for customers). Shared by the download/preview routes
 * and by the mailables that attach the same PDF, so what a user downloads is
 * exactly what the recipient receives.
 */
class DocumentPdfService
{
    public function __construct(private readonly OrderInvoiceNumberService $invoiceNumbers) {}

    /**
     * $showSupplierContact false prints the supplier's name only, without its
     * contact person, email, phone or address: the copy for a reader who may
     * not see supplier details (see SupplierVisibility). It is the default,
     * so a caller that does not decide gets the narrow copy.
     */
    public function purchaseOrder(PurchaseOrder $purchaseOrder, bool $showSupplierContact = false): DomPdf
    {
        return Pdf::loadView('pdf.purchase-order-invoice', $this->purchaseOrderViewData($purchaseOrder, $showSupplierContact));
    }

    /**
     * The data the purchase order PDF renders.
     *
     * @return array<string, mixed>
     */
    public function purchaseOrderViewData(PurchaseOrder $purchaseOrder, bool $showSupplierContact = false): array
    {
        $purchaseOrder->loadMissing(['items', 'organization', 'supplier']);

        return [
            'purchaseOrder' => $purchaseOrder,
            'organization' => $purchaseOrder->organization,
            'supplier' => $purchaseOrder->supplier,
            'showSupplierContact' => $showSupplierContact,
            // The organization's day, not the server's.
            'generatedDate' => OrganizationCalendar::today($purchaseOrder->organization)->format('F j, Y'),
            'exchangeRateSource' => self::exchangeRateSource($purchaseOrder),
            // Lines carry their own tax (by rate or as an amount): the lines
            // show net, tax and gross, and the totals list the tax per rate.
            'showLineTax' => $purchaseOrder->items->contains(fn ($item) => $item->tax_rate !== null || ! Money::isZero($item->tax)),
            'hasLineTaxRates' => $purchaseOrder->hasLineTaxRates(),
            'taxBreakdown' => $purchaseOrder->taxBreakdown(),
        ];
    }

    /**
     * Where the PO's exchange rate came from, for the PDF.
     */
    public static function exchangeRateSource(PurchaseOrder $purchaseOrder): string
    {
        $provider = app(ExchangeRateProviderRegistry::class)->nameFor($purchaseOrder->exchange_rate_provider);

        return match ($purchaseOrder->exchange_rate_source) {
            PurchaseOrder::RATE_SOURCE_MANUAL => 'Entered manually',
            PurchaseOrder::RATE_SOURCE_CONFIRMED => ($provider ?? 'Provider').' rate, confirmed manually',
            PurchaseOrder::RATE_SOURCE_FALLBACK => ($provider ?? 'Provider').' (fallback provider)',
            default => $provider ?? '',
        };
    }

    public function purchaseOrderFilename(PurchaseOrder $purchaseOrder): string
    {
        return $purchaseOrder->po_number.'.pdf';
    }

    /**
     * Render an order's invoice. The first time an invoice is generated for
     * an order it is assigned its invoice number, which it keeps from then on.
     *
     * The customer portal variant leaves payment references off: they are
     * staff-entered (transaction ids, cheque or bank references) and not
     * meant for the customer's self-service copy.
     *
     * $showPayments false leaves the payment rows, amount paid and balance
     * due off entirely: the staff copy for a user without view_payments.
     */
    public function orderInvoice(Order $order, bool $forCustomerPortal = false, bool $showPayments = true): DomPdf
    {
        // Issued plugin documents must not silently fall back to a different,
        // mutable invoice when their renderer is unavailable or deactivated.
        // The renderer gets the same two decisions the core invoice uses.
        $provider = $order->metadata['invoice_document_provider'] ?? null;
        if (is_string($provider) && $provider !== '') {
            $document = apply_filters('order_invoice_document', null, $provider, $order, $forCustomerPortal, $showPayments);
            abort_unless(is_array($document) && isset($document['view'], $document['data']), 409,
                'The plugin used to issue this invoice must be active before it can be downloaded or emailed.');

            return Pdf::loadView($document['view'], $document['data']);
        }

        return Pdf::loadView('pdf.invoice', $this->orderInvoiceViewData($order, $forCustomerPortal, $showPayments));
    }

    /**
     * The data the invoice view renders: the order with its lines, the
     * payments and refunds that still stand (voided ones are left off the
     * customer's document), and the discount and balance figures.
     *
     * @return array<string, mixed>
     */
    public function orderInvoiceViewData(Order $order, bool $forCustomerPortal = false, bool $showPayments = true): array
    {
        $this->invoiceNumbers->ensureAssigned($order);

        $order->loadMissing(['items', 'organization']);

        return [
            'order' => $order,
            'organization' => $order->organization,
            'invoiceNumber' => $order->invoice_number,
            // The invoice date: the organization's day, not the server's.
            'generatedDate' => OrganizationCalendar::today($order->organization)->format('F j, Y'),
            'lineDiscountTotal' => $order->lineDiscountTotal(),
            'orderDiscountAmount' => $order->orderDiscountAmount(),
            // Lines carry their own tax (by rate or as an amount): the lines
            // show net, tax and gross, and the totals list the tax per rate.
            'showLineTax' => $order->items->contains(fn ($item) => $item->tax_rate !== null || ! Money::isZero($item->tax)),
            'hasLineTaxRates' => $order->hasLineTaxRates(),
            'taxBreakdown' => $order->taxBreakdown(),
            'payments' => $showPayments
                ? $order->payments()->withoutGlobalScopes()->active()->orderBy('paid_at')->orderBy('id')->get()
                : collect(),
            'balanceDue' => $order->balanceDue(),
            'showPaymentReferences' => $showPayments && ! $forCustomerPortal,
            'showPaymentPosition' => $showPayments,
        ];
    }

    public function orderInvoiceFilename(Order $order): string
    {
        $this->invoiceNumbers->ensureAssigned($order);

        return $order->invoice_number.'.pdf';
    }
}
