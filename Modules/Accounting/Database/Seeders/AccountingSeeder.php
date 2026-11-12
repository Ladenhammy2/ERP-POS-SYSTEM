<?php

namespace Modules\Accounting\Database\Seeders;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\AccountSubType;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AccountingSeeder extends Seeder
{
    /**
     * Default Chart of Accounts. '*' marks system accounts that automated
     * postings depend on — they cannot be deleted or deactivated.
     *
     * @var array<string, array<int, array{0:string,1:string,2:string,3?:bool}>>
     */
    private const TREE = [
        'asset' => [
            ['1000', 'Assets', 'asset_group'],
            ['1010', 'Cash on Hand', 'cash', true],
            ['1020', 'Bank Account', 'bank', true],
            ['1030', 'Mobile Money', 'mobile_money', true],
            ['1040', 'Card Clearing', 'card', true],
            ['1050', 'Cheques in Hand', 'cheque', true],
            ['1060', 'Other Receipts', 'other', true],
            ['1100', 'Accounts Receivable', 'receivable', true],
            ['1150', 'Employee Advances', 'receivable', true],
            ['1200', 'Inventory', 'inventory', true],
        ],
        'liability' => [
            ['2000', 'Liabilities', 'liability_group'],
            ['2100', 'Accounts Payable', 'payable', true],
            ['2200', 'Tax Payable', 'tax', true],
            ['2300', 'Payroll Payable', 'payroll', true],
            ['2350', 'Payroll Deductions Payable', 'deductions_payable', true],
            ['2400', 'Expense Payable', 'expense_payable', true],
            ['2500', 'Customer Deposits', 'customer_deposits', true],
            ['2510', 'Refunds Payable', 'refunds_payable', true],
        ],
        'equity' => [
            ['3000', 'Equity', 'equity_group'],
            ['3100', "Owner's Equity", 'owners_equity', true],
            ['3110', 'Owner Contributions', 'owner_contributions', true],
            ['3120', 'Owner Drawings', 'owner_drawings', true],
            ['3900', 'Retained Earnings', 'retained_earnings', true],
            ['3950', 'Opening Balance Equity', 'opening_balance', true],
        ],
        'income' => [
            ['4000', 'Income', 'income_group'],
            ['4100', 'Sales Revenue', 'sales', true],
            ['4200', 'Sales Returns', 'sales_returns', true],
            ['4250', 'Cash Overage', 'other_income', true],
            ['4300', 'Sales Discounts', 'sales_discounts', true],
        ],
        'expense' => [
            ['5000', 'Expenses', 'expense_group'],
            ['5100', 'Cost of Goods Sold', 'cogs', true],
            ['5200', 'Operating Expenses', 'operating', true],
            ['5300', 'Payroll Expense', 'payroll', true],
            ['5350', 'Cash Shortage', 'other_expense', true],
            ['5400', 'Inventory Adjustments', 'inventory_adjustment', true],
            ['5999', 'Suspense Account', 'suspense', true],
        ],
    ];

    /**
     * Accounts that hold real money — selectable as payment accounts on
     * payment forms and listed on the Payment Accounts page.
     */
    private const PAYMENT_ACCOUNT_NUMBERS = ['1010', '1020', '1030', '1040', '1050', '1060'];

    /**
     * Default sub-types per account type — seeded as acc_account_sub_types
     * rows (is_system = true) so the CoA form offers a managed dropdown and
     * the Settings → Account Sub Types page has the standard categories.
     * Codes match TREE's account_sub_type values; accounts reference them
     * by code string.
     *
     * @var array<string, array<string, string>>
     */
    private const SUB_TYPES = [
        'asset' => [
            'asset_group' => 'Asset Group',
            'cash' => 'Cash and cash equivalents',
            'bank' => 'Bank',
            'mobile_money' => 'Mobile Money',
            'card' => 'Card Clearing',
            'cheque' => 'Cheques in Hand',
            'other' => 'Other Receipts',
            'receivable' => 'Accounts Receivable (A/R)',
            'inventory' => 'Inventory',
        ],
        'liability' => [
            'liability_group' => 'Liability Group',
            'payable' => 'Accounts Payable (A/P)',
            'tax' => 'Tax Payable',
            'payroll' => 'Payroll Payable',
            'deductions_payable' => 'Payroll Deductions Payable',
            'expense_payable' => 'Expense Payable',
            'customer_deposits' => 'Customer Deposits',
            'refunds_payable' => 'Refunds Payable',
        ],
        'equity' => [
            'equity_group' => 'Equity Group',
            'owners_equity' => "Owner's Equity",
            'owner_contributions' => 'Owner Contributions',
            'owner_drawings' => 'Owner Drawings',
            'retained_earnings' => 'Retained Earnings',
            'opening_balance' => 'Opening Balance Equity',
        ],
        'income' => [
            'income_group' => 'Income Group',
            'sales' => 'Sales Revenue',
            'sales_returns' => 'Sales Returns',
            'sales_discounts' => 'Sales Discounts',
            'other_income' => 'Other Income',
        ],
        'expense' => [
            'expense_group' => 'Expense Group',
            'cogs' => 'Cost of Goods Sold',
            'operating' => 'Operating Expenses',
            'payroll' => 'Payroll Expense',
            'other_expense' => 'Other Expenses',
            'inventory_adjustment' => 'Inventory Adjustments',
            'suspense' => 'Suspense',
        ],
    ];

    /**
     * Default event → account mappings (company-level, branch_id = null).
     * Keys are used by PostingService; values are account_numbers so they
     * resolve against the tree above. Users can re-map them per branch via
     * the Account Mappings settings screen.
     */
    private const DEFAULT_MAPPINGS = [
        'tender.cash' => '1010',
        'tender.bank_transfer' => '1020',
        'tender.mobile_money' => '1030',
        'tender.card' => '1040',
        'tender.cheque' => '1050',
        'tender.other' => '1060',
        // Applying a held deposit to a sale debits the liability, not cash.
        'tender.deposit' => '2500',
        'sale.customer_deposits' => '2500',
        // Store credit issued on a return lives in the same liability until
        // redeemed; unpaid non-cash refunds sit in Refunds Payable meanwhile.
        'tender.store_credit' => '2500',
        'sale.refunds_payable' => '2510',
        'sale.receivable' => '1100',
        'sale.revenue' => '4100',
        'sale.returns' => '4200',
        // Contra-revenue: line + invoice discounts land here so the P&L
        // shows gross revenue less discounts granted instead of only net.
        'sale.discounts' => '4300',
        'sale.tax_payable' => '2200',
        'sale.cogs' => '5100',
        'sale.inventory' => '1200',
        'purchase.inventory' => '1200',
        'purchase.payable' => '2100',
        'expense.operating' => '5200',
        'expense.payable' => '2400',
        'payroll.expense' => '5300',
        'payroll.payable' => '2300',
        'payroll.deductions_payable' => '2350',
        'payroll.tax_payable' => '2200',
        'payroll.tender' => '1010',
        'payroll.employee_advances' => '1150',
        'register.payin' => '3110',
        'register.payout' => '3120',
        'register.cash_short' => '5350',
        'register.cash_over' => '4250',
        'inventory.adjustment' => '5400',
        'equity.opening_balance' => '3950',
        'system.suspense' => '5999',
    ];

    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees accounting permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Accounting', 'code' => 'accounting.view', 'description' => 'Access the accounting module.'],
        ['name' => 'Manage Accounts', 'code' => 'accounts.manage', 'description' => 'Create, edit and deactivate chart of accounts.'],
        ['name' => 'View Journals', 'code' => 'journals.view', 'description' => 'View journal entries.'],
        ['name' => 'Create Journals', 'code' => 'journals.create', 'description' => 'Draft manual journal entries and transfers (posting requires approval).'],
        ['name' => 'Approve Journals', 'code' => 'journals.approve', 'description' => 'Approve draft journals so they post to the ledger — must be a different user than the creator.'],
        ['name' => 'Void Journals', 'code' => 'journals.void', 'description' => 'Void posted journal entries via reversal.'],
        ['name' => 'Manage Payments', 'code' => 'payments.manage', 'description' => 'Deposits, withdrawals and payment-account linking.'],
        ['name' => 'Manage Account Mappings', 'code' => 'accounting.mappings', 'description' => 'Configure which accounts POS events post to.'],
        ['name' => 'View Accounting Reports', 'code' => 'accounting.reports', 'description' => 'View trial balance, profit and loss, balance sheet and ledger reports.'],
        ['name' => 'Manage Accounting', 'code' => 'accounting.manage', 'description' => 'Full accounting access including period close.'],
    ];

    public function run(): void
    {
        static::seedPermissions();

        foreach (Company::all() as $company) {
            static::seedForCompany($company->id);
        }
    }

    /**
     * Upsert the module's permission codes and grant them to the admin role.
     */
    public static function seedPermissions(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $permission) {
            $ids[] = Permission::updateOrCreate(
                ['code' => $permission['code']],
                ['name' => $permission['name'], 'description' => $permission['description'], 'status' => 'active']
            )->id;
        }

        $adminRole = Role::where('code', 'admin')->first();
        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching($ids);
        }
    }

    /**
     * Idempotently seed the default CoA for one company. Callable when a
     * new company is created.
     */
    public static function seedForCompany(int $companyId): void
    {
        DB::transaction(function () use ($companyId) {
            foreach (self::SUB_TYPES as $type => $subTypes) {
                foreach ($subTypes as $code => $name) {
                    AccountSubType::withoutGlobalScopes()->updateOrCreate(
                        ['company_id' => $companyId, 'account_type' => $type, 'code' => $code],
                        ['name' => $name, 'is_system' => true]
                    );
                }
            }

            $groupIds = [];

            foreach (self::TREE as $type => $accounts) {
                foreach ($accounts as $row) {
                    [$number, $name, $subType] = $row;
                    $isSystem = $row[3] ?? false;
                    $isGroup = str_ends_with($subType, '_group');
                    $account = Account::withoutGlobalScopes()->updateOrCreate(
                        ['company_id' => $companyId, 'account_number' => $number],
                        [
                            'branch_id' => null,
                            'name' => $name,
                            'account_type' => $type,
                            'account_sub_type' => $subType,
                            'parent_id' => $isGroup ? null : ($groupIds[$type] ?? null),
                            'is_system' => $isSystem,
                            'is_active' => true,
                            'is_payment_account' => in_array($number, self::PAYMENT_ACCOUNT_NUMBERS, true),
                        ]
                    );

                    if ($isGroup) {
                        $groupIds[$type] = $account->id;
                    }
                }
            }

            $accountsByNumber = Account::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->pluck('id', 'account_number');

            foreach (self::DEFAULT_MAPPINGS as $key => $number) {
                $accountId = $accountsByNumber[$number] ?? null;
                if (!$accountId) {
                    continue;
                }

                AccountMapping::withoutGlobalScopes()->updateOrCreate(
                    ['company_id' => $companyId, 'branch_id' => null, 'key' => $key],
                    ['account_id' => $accountId]
                );
            }
        });
    }
}
