<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\User;
use App\Models\Branch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Http\Exceptions\HttpResponseException;

class PosRegister extends Model
{
    use BelongsToCompany;

    /** Payment methods that move physical cash through a drawer. */
    public const CASH_METHODS = ['CASH', 'CASH_UNLINKED'];

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'pos_registers';

    protected $fillable = [
        'company_id',
        'branch_id',
        'register_no',
        'user_id',
        'payment_account_id',
        'status',
        'opened_at',
        'closed_at',
        'opening_float',
        'closing_cash_count',
        'expected_cash',
        'variance',
        'total_sales',
        'total_cash_sales',
        'total_refunds',
        'total_payouts',
        'total_payins',
        'opening_notes',
        'closing_notes',
        'created_by',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'opening_float' => 'decimal:4',
        'closing_cash_count' => 'decimal:4',
        'expected_cash' => 'decimal:4',
        'variance' => 'decimal:4',
        'total_sales' => 'decimal:4',
        'total_cash_sales' => 'decimal:4',
        'total_refunds' => 'decimal:4',
        'total_payouts' => 'decimal:4',
        'total_payins' => 'decimal:4',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function movements()
    {
        return $this->hasMany(PosRegisterMovement::class, 'register_id');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'register_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public static function generateRegisterNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "REG-".now()->year."-";
        $key = 'posbot.register:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'register_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Get the active (OPEN) register for the current user at the resolved
     * working location — a session branch matches that branch's drawer, a
     * null session matches the company-level (Head Office) drawer.
     */
    public static function getActiveForUser(?int $branchId = null): ?self
    {
        $branchId = $branchId ?? Session::get('current_branch_id');

        return self::where('user_id', Auth::id())
            ->where('status', 'OPEN')
            ->where('branch_id', $branchId)
            ->first();
    }

    /**
     * Cash physically moves through a drawer: a CASH/CASH_UNLINKED payment,
     * refund, or payout (supplier/expense) must land in the actor's OPEN
     * register, or it never shows up on any Z-report (reconciliation counts
     * via register linkage).
     *
     * Returns the register that will absorb the money. Throws 422
     * `register_required` when none is open — unless the actor holds
     * `sales.cash_without_register` (exact-match — F6 keeps it out of the
     * `sales.manage` expansion, so it must be granted explicitly), in
     * which case a drawer-free cash movement is a deliberate,
     * permissioned act and null is returned.
     */
    public static function assertDrawerForCash(string $method, ?int $branchId = null): ?self
    {
        if (! in_array($method, self::CASH_METHODS, true)) {
            return null;
        }

        $register = self::getActiveForUser($branchId);

        if (! $register && ! Auth::user()?->hasPermission('sales.cash_without_register')) {
            throw new HttpResponseException(response()->json([
                'message' => __('Open a register before moving cash. Cash payments and refunds must go through an open drawer.'),
                'register_required' => true,
            ], 422));
        }

        return $register;
    }
}
