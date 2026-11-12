<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Services\POSbot\CustomerLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use App\Support\TableParams;

class PortalController extends Controller
{
    public function profile(Request $request): JsonResponse
    {
        $contact = $this->contact($request);

        return response()->json([
            'data' => $contact->only(
                'id', 'type', 'prefix', 'first_name', 'last_name', 'company_name',
                'email', 'mobile', 'alternate_number', 'tax_number',
                'address_line_1', 'address_line_2', 'city', 'state', 'country', 'zip_code'
            ),
        ]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $contact = $this->contact($request);

        if (! $contact->customer_id) {
            return response()->json(['data' => [], 'meta' => ['total' => 0]]);
        }

        $query = Sale::withoutGlobalScopes()
            ->where('customer_id', $contact->customer_id)
            ->where('company_id', $contact->company_id)
            // Drafts are unposted — a customer must never see them.
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->select('id', 'invoice_no', 'sale_date', 'due_date', 'grand_total', 'balance_due', 'payment_status', 'status');

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        return response()->json($query->latest('sale_date')->paginate(TableParams::perPage($request, 20)));
    }

    public function invoiceShow(Request $request, int $id): JsonResponse
    {
        $contact = $this->contact($request);

        $sale = Sale::withoutGlobalScopes()
            ->where('customer_id', $contact->customer_id)
            ->where('company_id', $contact->company_id)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->where('id', $id)
            ->with([
                'items.product:id,name,sku',
                'payments:id,sale_id,payment_date,amount,payment_method,reference_no',
            ])
            ->firstOrFail();

        return response()->json(['data' => $sale]);
    }

    public function invoicePdf(Request $request, int $id)
    {
        $contact = $this->contact($request);

        $sale = Sale::withoutGlobalScopes()
            ->where('customer_id', $contact->customer_id)
            ->where('company_id', $contact->company_id)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->where('id', $id)
            ->with(['customer', 'branch:id,name,code', 'items.product:id,name,sku', 'items.batch:id,batch_number'])
            ->firstOrFail();

        $company = \App\Models\Company::find($contact->company_id);

        $pdf = Pdf::loadView('sales.pdf', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => null,
            'logoMime' => 'image/png',
        ]);

        return $pdf->stream("invoice-{$sale->invoice_no}.pdf");
    }

    /**
     * Account ledger — sales + payments as a running statement.
     */
    public function ledger(Request $request): JsonResponse
    {
        $contact = $this->contact($request);

        if (! $contact->customer_id) {
            return response()->json(['data' => ['entries' => [], 'balance' => 0, 'opening_balance' => 0]]);
        }

        // Tenant check mirrors invoices()/invoiceShow(): a customer linked
        // to another company's contact must never produce a ledger.
        $customer = Customer::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->find($contact->customer_id);

        if (! $customer) {
            return response()->json(['data' => ['entries' => [], 'balance' => 0, 'opening_balance' => 0]]);
        }

        $statement = app(CustomerLedgerService::class)->statement($customer);

        return response()->json([
            'data' => [
                'entries' => $statement['entries'],
                'balance' => $statement['closing_balance'],
                'opening_balance' => $statement['opening_balance'],
            ],
        ]);
    }

    public function followups(Request $request): JsonResponse
    {
        $contact = $this->contact($request);

        return response()->json([
            'data' => CrmFollowup::withoutGlobalScopes()
                ->where('contact_id', $contact->id)
                ->where('company_id', $contact->company_id)
                ->whereIn('status', ['scheduled', 'overdue'])
                ->with('category:id,name,color_code')
                ->orderBy('start_datetime')
                ->limit(50)
                // No `description` — follow-up notes are internal ("call —
                // difficult customer"); the portal only needs the schedule.
                ->get(['id', 'title', 'start_datetime', 'end_datetime', 'status', 'category_id']),
        ]);
    }

    private function contact(Request $request): CrmContact
    {
        return CrmContact::withoutGlobalScopes()
            ->findOrFail($request->attributes->get('crm_contact_id'));
    }
}
