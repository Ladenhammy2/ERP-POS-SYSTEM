<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaCommission;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaReferral;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Models\SaSubscription;
use Modules\Superadmin\Services\SubscriptionService;
use Modules\Superadmin\Support\SaAudit;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $service) {}

    /** All subscriptions, server-paginated with filters. */
    public function index(Request $request): JsonResponse
    {
        $query = SaSubscription::with(['company:id,name', 'package:id,name,price,interval'])
            ->orderByDesc('id');

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($packageId = $request->input('package_id')) {
            $query->where('package_id', $packageId);
        }
        if ($search = trim((string) $request->input('search', ''))) {
            $query->whereHas('company', fn ($q) => $q->where('name', 'like', "%{$search}%"));
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    /** Offline payments awaiting review (or filtered by status). */
    public function payments(Request $request): JsonResponse
    {
        $query = SaPayment::with(['company:id,name', 'subscription.package:id,name'])
            ->orderByDesc('id');

        $query->where('status', $request->input('status', SaPayment::STATUS_PENDING));

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('company', fn ($c) => $c->where('name', 'like', "%{$search}%"))
                    ->orWhere('reference', 'like', "%{$search}%");
            });
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    /** Stream the payment proof — superadmin review only. */
    public function proof(SaPayment $payment): StreamedResponse
    {
        return MySubscriptionController::streamProof($payment);
    }

    public function approve(Request $request, SaPayment $payment): JsonResponse
    {
        $request->validate(['note' => 'nullable|string|max:1000']);

        $subscription = DB::transaction(function () use ($payment, $request) {
            $locked = SaPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SaPayment::STATUS_PENDING) {
                abort(422, __('Payment already reviewed.'));
            }

            $this->service->approvePayment($locked, Auth::id(), $request->input('note'));
            $this->creditReferrer($locked->fresh());
            $subscription = $locked->subscription()->with('package')->first();

            SaAudit::write('payment_approved', 'SaPayment', $locked->id, $locked->reference,
                "Approved offline payment of ".SaSetting::billingCurrency()." {$locked->amount} — {$subscription?->package?->name} activated for \"{$locked->company?->name}\""
                .($request->input('note') ? " (note: {$request->input('note')})" : ''),
                ['status' => SaPayment::STATUS_PENDING],
                ['status' => SaPayment::STATUS_APPROVED, 'reviewed_by' => Auth::id()],
                $locked->company_id);

            return $subscription;
        });

        $this->notifyOwner($payment->company_id, __('Subscription activated'),
            __('Hi,')."\n\n"
            .__('Your offline payment of :amount has been approved.', ['amount' => SaSetting::billingCurrency().' '.$payment->amount]).' '
            .__('Your :package subscription is now active:until.', [
                'package' => $subscription?->package?->name,
                'until' => $subscription?->ends_at ? __(' until :date', ['date' => $subscription->ends_at->toDateTimeString()]) : '',
            ])
            ."\n\n".__('All features are unlocked — welcome aboard.'));

        return response()->json(['message' => __('Payment approved — subscription activated.')]);
    }

    public function reject(Request $request, SaPayment $payment): JsonResponse
    {
        $validated = $request->validate(['note' => 'required|string|max:1000']);

        DB::transaction(function () use ($payment, $validated) {
            $locked = SaPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SaPayment::STATUS_PENDING) {
                abort(422, __('Payment already reviewed.'));
            }

            $this->service->rejectPayment($locked, Auth::id(), $validated['note']);

            SaAudit::write('payment_rejected', 'SaPayment', $locked->id, $locked->reference,
                "Rejected offline payment of ".SaSetting::billingCurrency()." {$locked->amount} from \"{$locked->company?->name}\" — {$validated['note']}",
                ['status' => SaPayment::STATUS_PENDING],
                ['status' => SaPayment::STATUS_REJECTED, 'reviewed_by' => Auth::id(), 'review_note' => $validated['note']],
                $locked->company_id);
        });

        $packageName = $payment->subscription()->with('package:id,name')->first()?->package?->name ?? __('your package');
        $this->notifyOwner($payment->company_id, __('Payment declined'),
            __('Hi,')."\n\n"
            .__('Your offline payment of :amount for :package was declined.', ['amount' => SaSetting::billingCurrency().' '.$payment->amount, 'package' => $packageName])."\n\n"
            .__('Reason: :note', ['note' => $validated['note']])."\n\n"
            .__('Please correct the issue and resubmit your proof of payment from the Subscription page.'));

        return response()->json(['message' => __('Payment rejected.')]);
    }

    /** Mail the company's registered owner (if known). */
    private function notifyOwner(int $companyId, string $subject, string $body): void
    {
        $email = SaCompanyMeta::where('company_id', $companyId)
            ->with('owner:id,email')->first()?->owner?->email;

        if ($email) {
            SendEmail::dispatch($email, $subject, $body);
        }
    }

    /** Approved payment on a referred company → commission for the affiliate. */
    private function creditReferrer(SaPayment $payment): void
    {
        $referral = SaReferral::with('affiliate')->where('company_id', $payment->company_id)->first();
        $affiliate = $referral?->affiliate;

        if (! $affiliate?->is_active) {
            return;
        }

        // Circular commissions are never credited — the affiliate's own
        // account can't be a member of the paying tenant, nor the address
        // the tenant was registered under. Backstop for self-referral
        // rows that predate the creation-time guard or were written by
        // another path: the payment approves normally, only the kickback
        // is withheld.
        $affiliateUser = $affiliate->user;
        if ($affiliateUser
            && ($affiliateUser->companies()->where('companies.id', $payment->company_id)->exists()
                || strtolower((string) $affiliateUser->email) === strtolower((string) $payment->company?->email))) {
            return;
        }

        SaCommission::create([
            'affiliate_id' => $affiliate->id,
            'payment_id' => $payment->id,
            'amount' => round((float) $payment->amount * ((float) $affiliate->commission_rate / 100), 4),
            'status' => 'pending',
        ]);
    }
}
