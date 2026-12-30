<?php

declare(strict_types=1);

namespace App\Http\Controllers\Purchasing;

use App\Domains\Documents\Services\DocumentPdfService;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Support\SupplierVisibility;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Controller for generating purchase order invoice PDFs.
 *
 * Handles PDF download and preview; the PDF itself comes from
 * DocumentPdfService, which the supplier email attaches too. The supplier's
 * contact block is printed only for a user who may see supplier details.
 */
class PurchaseOrderInvoiceController extends Controller
{
    public function __construct(private readonly DocumentPdfService $pdfs) {}

    /**
     * Download the invoice PDF for a purchase order.
     */
    public function download(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        $this->authorizePurchaseOrder($request, $purchaseOrder);

        return $this->pdfs->purchaseOrder($purchaseOrder, SupplierVisibility::allows($request->user()))
            ->download($this->pdfs->purchaseOrderFilename($purchaseOrder));
    }

    /**
     * Preview the invoice PDF for a purchase order in the browser.
     */
    public function preview(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        $this->authorizePurchaseOrder($request, $purchaseOrder);

        return $this->pdfs->purchaseOrder($purchaseOrder, SupplierVisibility::allows($request->user()))
            ->stream($this->pdfs->purchaseOrderFilename($purchaseOrder));
    }

    /**
     * Authorize that the user can access this purchase order's invoice.
     *
     * @throws HttpException
     */
    private function authorizePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): void
    {
        $user = $request->user();

        if ($purchaseOrder->organization_id !== $user->organization_id) {
            abort(403, 'Unauthorized access to this purchase order.');
        }
    }
}
