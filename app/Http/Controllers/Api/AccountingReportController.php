<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JournalEntryHeader;
use App\Models\LedgerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountingReportController extends Controller
{
    /** Rounding tolerance when deciding whether a report balances. */
    private const EPSILON = 0.005;

    /**
     * Entry statuses that have not hit the books and must stay out of every
     * report. `reversed` is deliberately absent: reversing writes a second,
     * mirror-image entry, so both sides have to be counted for them to cancel —
     * dropping the original would leave the reversal standing on its own and
     * invert the amount.
     */
    private const UNPOSTED_STATUSES = ['draft', 'pending', 'void', 'cancelled'];

    /**
     * Trial balance for a period.
     *
     * Movements are aggregated in SQL rather than by loading every journal line
     * into memory, and the period is honoured — the previous version summed the
     * whole ledger regardless of the dates the user picked, and reused the
     * running `balance` column so the "balance" shown never matched the debit
     * and credit columns beside it.
     */
    public function trialBalance(Request $request): JsonResponse
    {
        [$fromDate, $toDate] = $this->period($request);

        // Movement in the window, and everything before it collapsed into the
        // opening figure. The window alone is not a trial balance: from the
        // default 1 January, an asset account showed only this year's movement
        // under a column headed "balance". Unposted entries stay out, as they
        // do from every other report here.
        $sums = fn (callable $dates) => DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->tap($dates)
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')
            ->get()
            ->keyBy('account_id');

        $movement = $sums(fn ($q) => $q->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate]));
        $before = $sums(fn ($q) => $q->whereDate('h.entry_date', '<', $fromDate));

        /** A raw debit-minus-credit figure, split into the column it belongs in. */
        $sides = fn (float $net) => [round(max($net, 0), 2), round(max(-$net, 0), 2)];

        $accounts = DB::table('ledger_accounts')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type', 'posting_role', 'parent_id'])
            ->map(function ($row) use ($movement, $before, $sides) {
                $debits = (float) ($movement[$row->id]->d ?? 0);
                $credits = (float) ($movement[$row->id]->c ?? 0);
                $openD = (float) ($before[$row->id]->d ?? 0);
                $openC = (float) ($before[$row->id]->c ?? 0);

                [$openingDebit, $openingCredit] = $sides($openD - $openC);
                [$closingDebit, $closingCredit] = $sides(($openD + $debits) - ($openC + $credits));

                return [
                    'id' => $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'type' => $row->type,
                    'posting_role' => $row->posting_role,
                    'parent_id' => $row->parent_id,
                    'debits' => round($debits, 2),
                    'credits' => round($credits, 2),
                    // Movement for the period, on the account's normal side.
                    'balance' => round(LedgerAccount::signedDelta($row->type, $debits, $credits), 2),
                    'opening_debit' => $openingDebit,
                    'opening_credit' => $openingCredit,
                    'closing_debit' => $closingDebit,
                    'closing_credit' => $closingCredit,
                    'opening_balance' => round(LedgerAccount::signedDelta($row->type, $openD, $openC), 2),
                    'closing_balance' => round(LedgerAccount::signedDelta($row->type, $openD + $debits, $openC + $credits), 2),
                ];
            });

        $total = fn (string $key) => round($accounts->sum($key), 2);
        $totalDebits = $total('debits');
        $totalCredits = $total('credits');

        return response()->json([
            'success' => true,
            'message' => 'Trial balance retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                // Accounts with nothing to show in any column only add noise.
                'accounts' => $accounts->filter(fn ($a) => $a['debits'] != 0.0 || $a['credits'] != 0.0
                    || $a['closing_debit'] != 0.0 || $a['closing_credit'] != 0.0
                    || $a['opening_debit'] != 0.0 || $a['opening_credit'] != 0.0)->values(),
                'all_accounts' => $accounts,
                'totals' => [
                    'debits' => $totalDebits,
                    'credits' => $totalCredits,
                    'opening_debits' => $total('opening_debit'),
                    'opening_credits' => $total('opening_credit'),
                    'closing_debits' => $total('closing_debit'),
                    'closing_credits' => $total('closing_credit'),
                ],
                'difference' => round($totalDebits - $totalCredits, 2),
                'is_balanced' => abs($totalDebits - $totalCredits) < self::EPSILON,
                'closing_difference' => round($total('closing_debit') - $total('closing_credit'), 2),
                // Surfaced so a corrupt entry is visible here instead of quietly
                // skewing every downstream statement.
                'unbalanced_entries' => $this->unbalancedEntries($fromDate, $toDate),
            ],
        ]);
    }

    /**
     * Accounts whose movement is a deduction from revenue rather than revenue.
     * They are credit-normal by type but debit-normal in reality, so they must
     * be shown as deductions instead of being buried in the revenue list as
     * negative numbers.
     */
    private const CONTRA_REVENUE_ROLES = ['sales_returns', 'sales_discounts'];

    /** Accounts that make up the cost of what was sold, above the gross margin line. */
    private const COST_OF_SALES_ROLES = ['cogs'];

    /**
     * Income statement for a period.
     *
     * Reported in the standard stepped form rather than as two flat lists:
     *
     *     gross revenue − returns and discounts   = net revenue
     *     net revenue   − cost of goods sold      = gross profit
     *     gross profit  − operating expenses      = net income
     *
     * The previous version summed every revenue account into one figure and
     * every expense account into another, which put cost of goods sold in the
     * same bucket as salaries and rent. That makes the gross margin — the single
     * number that says whether the trading itself is profitable — impossible to
     * read off the statement, and it is the reason the split matters here now
     * that sales actually post their cost.
     */
    public function incomeStatement(Request $request): JsonResponse
    {
        [$fromDate, $toDate] = $this->period($request);

        $current = $this->buildIncomeStatement($fromDate, $toDate);

        // The same span immediately before this one, so a figure can be read as
        // better or worse rather than just large or small.
        [$prevFrom, $prevTo] = $this->precedingPeriod($fromDate, $toDate);
        $previous = $this->buildIncomeStatement($prevFrom, $prevTo);

        return response()->json([
            'success' => true,
            'message' => 'Income statement retrieved successfully',
            'data' => $current + [
                // Kept flat alongside the stepped figures: the previous shape of
                // this endpoint is what the screen already binds to.
                'comparison' => [
                    'period' => ['from' => $prevFrom, 'to' => $prevTo],
                    'net_revenue' => $previous['net_revenue'],
                    'gross_profit' => $previous['gross_profit'],
                    'operating_expenses' => $previous['operating_expenses']['total'],
                    'net_income' => $previous['net_income'],
                ],
                // An entry whose own lines do not add up skews every figure
                // above, so it is reported with the statement rather than being
                // discoverable only on the trial balance.
                'unbalanced_entries' => $this->unbalancedEntries($fromDate, $toDate),
                'warnings' => $this->incomeStatementWarnings($current),
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function buildIncomeStatement(string $fromDate, string $toDate): array
    {
        $rows = $this->movementsByType(['revenue', 'expense'], $fromDate, $toDate);

        // A parent heading such as "4000 الإيرادات" carries no postings of its
        // own; listing it, and every untouched account, buried the handful of
        // lines that actually moved.
        $moved = fn ($r) => abs((float) $r->debits) > self::EPSILON || abs((float) $r->credits) > self::EPSILON;

        $line = fn ($r, float $amount) => [
            'id' => $r->id,
            'code' => $r->code,
            'name' => $r->name,
            'posting_role' => $r->posting_role,
            'amount' => round($amount, 2),
        ];

        $revenueRows = $rows->where('type', 'revenue')->filter($moved);
        $expenseRows = $rows->where('type', 'expense')->filter($moved);

        // Contra-revenue is debit-normal, so its deduction is debits − credits.
        $contraRevenue = $revenueRows
            ->filter(fn ($r) => in_array($r->posting_role, self::CONTRA_REVENUE_ROLES, true))
            ->map(fn ($r) => $line($r, (float) $r->debits - (float) $r->credits))
            ->values();

        $grossRevenue = $revenueRows
            ->reject(fn ($r) => in_array($r->posting_role, self::CONTRA_REVENUE_ROLES, true))
            ->map(fn ($r) => $line($r, (float) $r->credits - (float) $r->debits))
            ->values();

        $costOfSales = $expenseRows
            ->filter(fn ($r) => in_array($r->posting_role, self::COST_OF_SALES_ROLES, true))
            ->map(fn ($r) => $line($r, (float) $r->debits - (float) $r->credits))
            ->values();

        $operatingExpenses = $expenseRows
            ->reject(fn ($r) => in_array($r->posting_role, self::COST_OF_SALES_ROLES, true))
            ->map(fn ($r) => $line($r, (float) $r->debits - (float) $r->credits))
            ->values();

        $grossRevenueTotal = round($grossRevenue->sum('amount'), 2);
        $contraTotal = round($contraRevenue->sum('amount'), 2);
        $netRevenue = round($grossRevenueTotal - $contraTotal, 2);
        $costOfSalesTotal = round($costOfSales->sum('amount'), 2);
        $grossProfit = round($netRevenue - $costOfSalesTotal, 2);
        $operatingTotal = round($operatingExpenses->sum('amount'), 2);
        $netIncome = round($grossProfit - $operatingTotal, 2);

        return [
            'period' => ['from' => $fromDate, 'to' => $toDate],

            'gross_revenue' => ['total' => $grossRevenueTotal, 'accounts' => $grossRevenue],
            'contra_revenue' => ['total' => $contraTotal, 'accounts' => $contraRevenue],
            'net_revenue' => $netRevenue,

            'cost_of_sales' => ['total' => $costOfSalesTotal, 'accounts' => $costOfSales],
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $this->marginPct($grossProfit, $netRevenue),

            'operating_expenses' => ['total' => $operatingTotal, 'accounts' => $operatingExpenses],
            'net_income' => $netIncome,
            'net_margin_pct' => $this->marginPct($netIncome, $netRevenue),

            // The original two-bucket shape, so existing callers keep working.
            // `revenue.total` is net of returns and discounts, which is what the
            // net income figure has always been computed from.
            'revenue' => [
                'total' => $netRevenue,
                // Deductions carry their old sign here: negative inside the flat
                // revenue list is what nets them off its total.
                'accounts' => $grossRevenue->concat(
                    $contraRevenue->map(fn ($a) => array_merge($a, ['amount' => round(-$a['amount'], 2)]))
                )->values(),
            ],
            'expenses' => [
                'total' => round($costOfSalesTotal + $operatingTotal, 2),
                'accounts' => $costOfSales->concat($operatingExpenses)->values(),
            ],
        ];
    }

    /**
     * Margin as a percentage of net revenue. Undefined rather than zero when
     * there is no revenue — a period with costs and no sales has no margin, and
     * reporting 0% would read as breaking even.
     */
    private function marginPct(float $amount, float $netRevenue): ?float
    {
        if (abs($netRevenue) < self::EPSILON) {
            return null;
        }

        return round(($amount / $netRevenue) * 100, 1);
    }

    /**
     * Conditions that make the statement misleading even though every figure on
     * it is arithmetically right. Surfaced rather than silently rendered.
     *
     * @param  array<string,mixed>  $statement
     * @return array<int,array{level:string,message:string}>
     */
    private function incomeStatementWarnings(array $statement): array
    {
        $warnings = [];

        // Cost booked with no sale behind it: the goods left but the invoice was
        // never raised or never reached the ledger, so the period shows a loss
        // that the business did not actually make.
        if ($statement['cost_of_sales']['total'] > self::EPSILON && abs($statement['net_revenue']) < self::EPSILON) {
            $warnings[] = [
                'level' => 'error',
                'message' => 'سُجّلت تكلفة بضاعة مباعة دون أي إيراد مقابل في الفترة — تحقق من أن فواتير المبيعات مُرحَّلة إلى دفتر الأستاذ.',
            ];
        }

        if ($statement['net_revenue'] > self::EPSILON && $statement['cost_of_sales']['total'] < self::EPSILON) {
            $warnings[] = [
                'level' => 'warning',
                'message' => 'لا توجد تكلفة بضاعة مباعة مقابل إيرادات الفترة — مجمل الربح مبالغ فيه. تأكد من تسعير تكلفة المنتجات ومن ترحيل قيود الشحن.',
            ];
        }

        if ($statement['contra_revenue']['total'] < -self::EPSILON) {
            $warnings[] = [
                'level' => 'warning',
                'message' => 'رصيد حسابات المردودات والخصومات دائن — وهو عكس طبيعتها، ما يشير إلى قيد مُدخل بالاتجاه الخاطئ.',
            ];
        }

        return $warnings;
    }

    /**
     * The period of equal length ending the day before this one starts, so a
     * month is compared with a month and a quarter with a quarter.
     *
     * @return array{0:string,1:string}
     */
    private function precedingPeriod(string $fromDate, string $toDate): array
    {
        $from = \Carbon\Carbon::parse($fromDate);
        $to = \Carbon\Carbon::parse($toDate);

        // Inclusive day count, so a single-day period compares against the day before.
        $days = $from->diffInDays($to) + 1;

        return [
            $from->copy()->subDays($days)->toDateString(),
            $from->copy()->subDay()->toDateString(),
        ];
    }

    /**
     * Balance sheet as at a date.
     *
     * The previous version listed asset, liability and equity balances and then
     * checked A = L + E — which could never be true, because the period's
     * profit lives in the revenue and expense accounts until it is closed out.
     * The result is now carried into equity as "current period result", exactly
     * as a closing entry would, so the statement balances whenever the
     * underlying journal does.
     */
    public function balanceSheet(Request $request): JsonResponse
    {
        $asOf = $request->input('as_of', now()->toDateString());
        $from = '1900-01-01';

        $rows = $this->movementsByType(['asset', 'liability', 'equity', 'revenue', 'expense'], $from, $asOf);

        $balanceOf = fn ($row) => round(
            LedgerAccount::signedDelta($row->type, (float) $row->debits, (float) $row->credits),
            2
        );

        $group = fn (string $type) => $rows->where('type', $type)
            ->map(fn ($r) => [
                'id' => $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'balance' => $balanceOf($r),
            ])
            ->filter(fn ($a) => abs($a['balance']) > self::EPSILON)
            ->values();

        $assets = $group('asset');
        $liabilities = $group('liability');
        $equity = $group('equity');

        $totalRevenue = round($rows->where('type', 'revenue')->sum(fn ($r) => (float) $r->credits - (float) $r->debits), 2);
        $totalExpense = round($rows->where('type', 'expense')->sum(fn ($r) => (float) $r->debits - (float) $r->credits), 2);
        $currentResult = round($totalRevenue - $totalExpense, 2);

        $totalAssets = round($assets->sum('balance'), 2);
        $totalLiabilities = round($liabilities->sum('balance'), 2);
        $totalEquityPosted = round($equity->sum('balance'), 2);
        $totalEquity = round($totalEquityPosted + $currentResult, 2);

        return response()->json([
            'success' => true,
            'message' => 'Balance sheet retrieved successfully',
            'data' => [
                'as_of' => $asOf,
                'assets' => ['total' => $totalAssets, 'accounts' => $assets],
                'liabilities' => ['total' => $totalLiabilities, 'accounts' => $liabilities],
                'equity' => [
                    'total' => $totalEquity,
                    'accounts' => $equity,
                    'posted_total' => $totalEquityPosted,
                    // Unclosed profit for the period, shown as its own equity line.
                    'current_period_result' => $currentResult,
                ],
                'totals' => [
                    'assets' => $totalAssets,
                    'liabilities_and_equity' => round($totalLiabilities + $totalEquity, 2),
                ],
                'difference' => round($totalAssets - ($totalLiabilities + $totalEquity), 2),
                'is_balanced' => abs($totalAssets - ($totalLiabilities + $totalEquity)) < self::EPSILON,
            ],
        ]);
    }

    /**
     * Every movement on one account over a period, with a running balance.
     *
     * The ledger screen built this in the browser: it pulled the last 200
     * journal entries for the account, flattened their lines and ran a total
     * from zero. Three things were wrong with that, and all three showed up as
     * a statement that disagreed with the account balance printed above it —
     * the period was ignored, anything past the 200th entry silently vanished,
     * and starting from zero meant the running figure only matched reality for
     * an account that had never been touched before the first row shown.
     *
     * What makes a statement readable is the opening balance: everything that
     * happened before the period, as one number, so each row after it can be
     * followed to a closing figure that is the account's actual position.
     */
    public function accountStatement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => 'required|integer|exists:ledger_accounts,id',
            'per_page' => 'nullable|integer|min:1|max:500',
        ]);

        [$fromDate, $toDate] = $this->period($request);
        $account = LedgerAccount::findOrFail($validated['account_id']);

        // Everything before the window, collapsed into the one figure the
        // period opens from.
        $before = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->where('l.account_id', $account->id)
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereDate('h.entry_date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')
            ->first();

        $opening = round(
            LedgerAccount::signedDelta($account->type, (float) $before->d, (float) $before->c),
            2
        );

        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->where('l.account_id', $account->id)
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
            ->orderBy('h.entry_date')
            ->orderBy('h.id')
            ->orderBy('l.id')
            ->select([
                'l.id',
                'l.debit',
                'l.credit',
                'l.description as line_description',
                'h.id as entry_id',
                'h.entry_number',
                'h.entry_date',
                'h.description',
                'h.source_module',
                'h.status',
                'h.posting_key',
            ])
            ->get();

        $balance = $opening;

        $movements = $rows->map(function ($row) use (&$balance, $account) {
            $debit = round((float) $row->debit, 2);
            $credit = round((float) $row->credit, 2);
            $balance = round($balance + LedgerAccount::signedDelta($account->type, $debit, $credit), 2);

            return [
                'id' => $row->id,
                'entry_id' => $row->entry_id,
                'entry_number' => $row->entry_number,
                'entry_date' => $row->entry_date,
                // The line's own wording when it has one: "تحصيل - PAY-000012"
                // says more than the header's summary of the whole entry.
                'description' => $row->line_description ?: $row->description,
                'source_module' => $row->source_module,
                'status' => $row->status,
                'posting_key' => $row->posting_key,
                'debit' => $debit,
                'credit' => $credit,
                'balance' => $balance,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Account statement retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                'account' => [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'posting_role' => $account->posting_role,
                ],
                'opening_balance' => $opening,
                'movements' => $movements,
                'totals' => [
                    'debits' => round($movements->sum('debit'), 2),
                    'credits' => round($movements->sum('credit'), 2),
                ],
                'closing_balance' => $balance,
                // The account's own cached balance, so a statement that does not
                // land on it is visible here rather than being taken on trust.
                'stored_balance' => round((float) $account->balance, 2),
                'matches_stored_balance' => abs($balance - (float) $account->balance) < self::EPSILON,
            ],
        ]);
    }

    /**
     * Which part of the business made the money.
     *
     * The income statement says whether the company was profitable. It cannot
     * say which branch was, and that is usually the question worth asking: a
     * company can be comfortably profitable while one location loses money
     * every month, and a combined statement will never mention it.
     *
     * Lines with no centre are reported as their own column rather than being
     * spread across the branches. A shared cost genuinely belongs to none of
     * them, and apportioning it — by turnover, by headcount, by anything —
     * invents a precision the reader would then take for a measurement.
     */
    public function costCenterStatement(Request $request): JsonResponse
    {
        [$fromDate, $toDate] = $this->period($request);

        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('cost_centers as c', 'c.id', '=', 'l.cost_center_id')
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
            ->whereIn('a.type', ['revenue', 'expense'])
            ->groupBy('l.cost_center_id', 'c.code', 'c.name', 'c.is_active', 'a.id', 'a.code', 'a.name', 'a.type', 'a.posting_role')
            ->selectRaw('l.cost_center_id, c.code, c.name, c.is_active, a.id as account_id, a.code as account_code,
                         a.name as account_name, a.type, a.posting_role,
                         COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c_amount')
            ->get();

        $centers = [];

        foreach ($rows as $row) {
            $key = $row->cost_center_id ?: 0;

            $centers[$key] ??= [
                'id' => $row->cost_center_id,
                'code' => $row->code,
                'name' => $row->name ?: 'غير موزّع',
                'is_active' => $row->cost_center_id ? (bool) $row->is_active : null,
                'revenue' => 0.0,
                'cost_of_sales' => 0.0,
                'operating_expenses' => 0.0,
                'accounts' => [],
            ];

            $amount = round(
                LedgerAccount::signedDelta($row->type, (float) $row->d, (float) $row->c_amount),
                2
            );

            if ($row->type === 'revenue') {
                // Returns and discounts are debit-normal here, so this nets
                // them off rather than adding them to revenue.
                $bucket = 'revenue';
                $amount = in_array($row->posting_role, self::CONTRA_REVENUE_ROLES, true) ? -$amount : $amount;
            } else {
                $bucket = in_array($row->posting_role, self::COST_OF_SALES_ROLES, true)
                    ? 'cost_of_sales'
                    : 'operating_expenses';
            }

            $centers[$key][$bucket] = round($centers[$key][$bucket] + $amount, 2);

            // The accounts behind the centre's figures: a result that cannot
            // be taken apart cannot be questioned.
            $centers[$key]['accounts'][] = [
                'id' => $row->account_id,
                'code' => $row->account_code,
                'name' => $row->account_name,
                'section' => $bucket,
                'amount' => $amount,
            ];
        }

        $centers = collect($centers)
            ->map(function (array $center) {
                $center['gross_profit'] = round($center['revenue'] - $center['cost_of_sales'], 2);
                $center['net_result'] = round($center['gross_profit'] - $center['operating_expenses'], 2);
                $center['margin_percentage'] = abs($center['revenue']) > self::EPSILON
                    ? round(($center['gross_profit'] / $center['revenue']) * 100, 1)
                    : null;
                $order = ['revenue' => 0, 'cost_of_sales' => 1, 'operating_expenses' => 2];
                $center['accounts'] = collect($center['accounts'])
                    ->reject(fn ($account) => abs($account['amount']) < self::EPSILON)
                    ->sortBy([
                        fn ($a, $b) => $order[$a['section']] <=> $order[$b['section']],
                        fn ($a, $b) => abs($b['amount']) <=> abs($a['amount']),
                    ])
                    ->values()
                    ->all();

                return $center;
            })
            // Unattributed last: it is a residue, not a branch.
            ->sortBy(fn ($center) => $center['id'] === null ? PHP_INT_MAX : -$center['revenue'])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Cost centre statement retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                'centers' => $centers,
                'totals' => [
                    'revenue' => round($centers->sum('revenue'), 2),
                    'cost_of_sales' => round($centers->sum('cost_of_sales'), 2),
                    'operating_expenses' => round($centers->sum('operating_expenses'), 2),
                    'net_result' => round($centers->sum('net_result'), 2),
                ],
                // What could not be attributed, stated rather than buried: a
                // large share here means the dimension is not being captured,
                // and every per-branch figure beside it is that much less
                // complete.
                'unattributed_share' => $this->unattributedShare($centers),
            ],
        ]);
    }

    /** How much of the period's activity belongs to no centre, as a percentage. */
    private function unattributedShare(\Illuminate\Support\Collection $centers): ?float
    {
        $activity = $centers->sum(fn ($c) => abs($c['revenue']) + abs($c['cost_of_sales']) + abs($c['operating_expenses']));

        if ($activity < self::EPSILON) {
            return null;
        }

        $unattributed = $centers->firstWhere('id', null);

        if (! $unattributed) {
            return 0.0;
        }

        $share = abs($unattributed['revenue']) + abs($unattributed['cost_of_sales'])
            + abs($unattributed['operating_expenses']);

        return round(($share / $activity) * 100, 1);
    }

    /**
     * Every document behind one party's balance.
     *
     * The aging report answers "who owes what"; this answers the question that
     * follows it, which is the one an actual conversation needs: *why*. A
     * customer disputing a figure, or a supplier's month-end reconciliation,
     * needs the documents in order with a balance running through them — not a
     * total, and not the general ledger's receivables account, which pools
     * every customer into one column.
     *
     * Built from the documents rather than from journal lines, because the
     * ledger records the movement and not the party: a receivable line says
     * 400 moved, and only the invoice behind it says whose 400 it was.
     */
    /**
     * The party statement for one customer, open to whoever may see that
     * customer: a sales rep (User::isSalesScoped) only for the clients they
     * serve, everyone else for any.
     */
    public function customerStatement(Request $request, int $customer): JsonResponse
    {
        if (! $request->user()?->servesCustomer($customer)) {
            abort(403, 'هذا العميل غير مسند إليك.');
        }

        $request->merge(['type' => 'customer', 'party_id' => $customer]);

        return $this->partyStatement($request);
    }

    public function partyStatement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|in:customer,supplier',
            'party_id' => 'required|integer',
        ]);

        [$fromDate, $toDate] = $this->period($request);

        $isCustomer = $validated['type'] === 'customer';
        $partyId = (int) $validated['party_id'];

        $partyColumns = ['id', 'name', 'balance', 'phone', 'company', 'address'];
        $party = $isCustomer
            ? DB::table('customers')->where('id', $partyId)->first($partyColumns)
            : DB::table('suppliers')->where('id', $partyId)->first($partyColumns);

        if (! $party) {
            return response()->json([
                'success' => false,
                'message' => 'الطرف غير موجود.',
                'data' => null,
            ], 404);
        }

        $documents = $isCustomer
            ? $this->customerDocuments($partyId)
            : $this->supplierDocuments($partyId);

        // Everything before the window collapses into the opening figure, so
        // each row after it can be followed to a closing balance that is the
        // party's actual position.
        $opening = round(
            collect($documents)
                ->filter(fn ($row) => $row['date'] < $fromDate)
                ->sum(fn ($row) => $row['debit'] - $row['credit']),
            2
        );

        $rows = collect($documents)
            ->filter(fn ($row) => $row['date'] >= $fromDate && $row['date'] <= $toDate)
            ->sortBy([
                ['date', 'asc'],
                ['datetime', 'asc'],
                ['type_order', 'asc'],
                ['id', 'asc'],
                ['number', 'asc'],
            ])
            ->values();

        $balance = $opening;

        $movements = $rows->map(function ($row) use (&$balance) {
            $balance = round($balance + $row['debit'] - $row['credit'], 2);

            return $row + ['balance' => $balance];
        });

        // A customer's balance is what they owe us; a supplier's is what we owe
        // them, which is the same figure read from the other side.
        $stored = round((float) $party->balance, 2) * ($isCustomer ? 1 : -1);

        return response()->json([
            'success' => true,
            'message' => 'Party statement retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                'party' => [
                    'id' => $party->id,
                    'name' => $party->name,
                    'type' => $validated['type'],
                    'phone' => $party->phone ?? null,
                    'company' => $party->company ?? null,
                    'address' => $party->address ?? null,
                ],
                'opening_balance' => $opening,
                'movements' => $movements,
                'totals' => [
                    'debits' => round($movements->sum('debit'), 2),
                    'credits' => round($movements->sum('credit'), 2),
                ],
                'closing_balance' => $balance,
                'stored_balance' => $stored,
                // The documents and the party record must add up to the same
                // number; when they do not, one of them missed a movement.
                'matches_stored_balance' => abs($balance - $stored) < self::EPSILON,
            ],
        ]);
    }

    /**
     * What a customer was billed and what they paid.
     *
     * @return array<int,array<string,mixed>>
     */
    private function customerDocuments(int $customerId): array
    {
        $rows = [];

        foreach (DB::table('invoices')->where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled')
            ->get(['id', 'invoice_number', 'created_at', 'total', 'payment_method', 'notes', 'due_date']) as $invoice) {
            $createdAt = (string) $invoice->created_at;
            $date = substr($createdAt, 0, 10);
            $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
            $rows[] = [
                'id' => $invoice->id,
                'datetime' => $createdAt,
                'date' => $date,
                'time' => substr($time, 0, 5),
                'type' => 'invoice',
                'type_order' => 1,
                'label' => 'فاتورة',
                'number' => (string) $invoice->invoice_number,
                'debit' => round((float) $invoice->total, 2),
                'credit' => 0.0,
                'payment_method' => $invoice->payment_method ?? null,
                'notes' => $invoice->notes ?? null,
                'due_date' => $invoice->due_date ?? null,
            ];
        }

        foreach (DB::table('payments')->where('customer_id', $customerId)
            ->get(['id', 'payment_number', 'payment_date', 'amount', 'payment_method', 'notes', 'reference', 'created_at']) as $payment) {
            $amount = round((float) $payment->amount, 2);
            $createdAt = (string) $payment->created_at;
            $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
            $pDate = substr((string) $payment->payment_date, 0, 10);
            $datetime = "{$pDate} {$time}";
            $rows[] = [
                'id' => $payment->id,
                'datetime' => $datetime,
                'date' => $pDate,
                'time' => substr($time, 0, 5),
                'type' => 'payment',
                'type_order' => $amount < 0 ? 2 : 4,
                'label' => $amount < 0 ? 'استرداد' : 'تحصيل',
                'number' => (string) $payment->payment_number,
                'debit' => $amount < 0 ? abs($amount) : 0.0,
                'credit' => $amount > 0 ? $amount : 0.0,
                'payment_method' => $payment->payment_method ?? null,
                'notes' => $payment->notes ?? null,
                'reference' => $payment->reference ?? null,
            ];
        }

        foreach (DB::table('credit_notes')->where('customer_id', $customerId)
            ->whereNull('deleted_at')
            ->get(['id', 'credit_note_number', 'issue_date', 'total', 'reason', 'notes', 'created_at']) as $note) {
            $createdAt = (string) $note->created_at;
            $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
            $nDate = substr((string) $note->issue_date, 0, 10);
            $datetime = "{$nDate} {$time}";
            $rows[] = [
                'id' => $note->id,
                'datetime' => $datetime,
                'date' => $nDate,
                'time' => substr($time, 0, 5),
                'type' => 'credit_note',
                'type_order' => 3,
                'label' => 'إشعار دائن',
                'number' => (string) $note->credit_note_number,
                'debit' => 0.0,
                'credit' => round((float) $note->total, 2),
                'notes' => $note->notes ?: $note->reason,
            ];
        }

        return $rows;
    }

    /**
     * What a supplier delivered and what they were paid. Debits reduce what we
     * owe, so the running balance reads as the debt from our side.
     *
     * @return array<int,array<string,mixed>>
     */
    private function supplierDocuments(int $supplierId): array
    {
        $rows = [];

        $receipts = DB::table('purchase_receipts as r')
            ->leftJoin('purchase_receipt_items as i', 'i.purchase_receipt_id', '=', 'r.id')
            ->where('r.supplier_id', $supplierId)
            ->groupBy('r.id', 'r.receipt_number', 'r.receipt_date', 'r.tax_amount', 'r.notes', 'r.created_at')
            ->selectRaw('r.id, r.receipt_number, r.receipt_date, r.tax_amount, r.notes, r.created_at,
                         COALESCE(SUM(i.quantity * i.unit_price), 0) as goods')
            ->get();

        foreach ($receipts as $receipt) {
            $createdAt = (string) $receipt->created_at;
            $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
            $rDate = substr((string) $receipt->receipt_date, 0, 10);
            $datetime = "{$rDate} {$time}";
            $rows[] = [
                'id' => $receipt->id,
                'datetime' => $datetime,
                'date' => $rDate,
                'time' => substr($time, 0, 5),
                'type' => 'receipt',
                'type_order' => 1,
                'label' => 'إيصال استلام',
                'number' => (string) $receipt->receipt_number,
                'debit' => 0.0,
                'credit' => round((float) $receipt->goods + (float) $receipt->tax_amount, 2),
                'notes' => $receipt->notes ?? null,
            ];
        }

        if (DB::getSchemaBuilder()->hasColumn('landed_costs', 'supplier_id')) {
            foreach (DB::table('landed_costs as l')
                ->leftJoin('purchase_receipts as r', 'r.id', '=', 'l.purchase_receipt_id')
                ->where('l.supplier_id', $supplierId)
                ->selectRaw('l.id, l.created_at, r.receipt_number,
                             (l.shipping_charges + l.customs_duties + l.insurance_cost + l.other_charges) as total')
                ->get() as $landed) {
                $createdAt = (string) $landed->created_at;
                $rows[] = [
                    'id' => $landed->id,
                    'datetime' => $createdAt,
                    'date' => substr($createdAt, 0, 10),
                    'time' => strlen($createdAt) >= 19 ? substr($createdAt, 11, 5) : '00:00',
                    'type' => 'landed_cost',
                    'type_order' => 2,
                    'label' => 'تكاليف إضافية',
                    'number' => (string) ($landed->receipt_number ?? ('#'.$landed->id)),
                    'debit' => 0.0,
                    'credit' => round((float) $landed->total, 2),
                ];
            }
        }

        foreach (DB::table('supplier_payments')->where('supplier_id', $supplierId)
            ->whereNull('deleted_at')
            ->get(['id', 'payment_number', 'payment_date', 'amount', 'payment_method', 'notes', 'reference', 'created_at']) as $payment) {
            $createdAt = (string) $payment->created_at;
            $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
            $pDate = substr((string) $payment->payment_date, 0, 10);
            $datetime = "{$pDate} {$time}";
            $rows[] = [
                'id' => $payment->id,
                'datetime' => $datetime,
                'date' => $pDate,
                'time' => substr($time, 0, 5),
                'type' => 'payment',
                'type_order' => 4,
                'label' => 'سداد',
                'number' => (string) $payment->payment_number,
                'debit' => round((float) $payment->amount, 2),
                'credit' => 0.0,
                'payment_method' => $payment->payment_method ?? null,
                'notes' => $payment->notes ?? null,
                'reference' => $payment->reference ?? null,
            ];
        }

        if (DB::getSchemaBuilder()->hasTable('purchase_returns')) {
            foreach (DB::table('purchase_returns')->where('supplier_id', $supplierId)
                ->whereNull('deleted_at')
                ->get(['id', 'return_number', 'return_date', 'credit_amount', 'tax_amount', 'notes', 'reason', 'created_at']) as $return) {
                $createdAt = (string) $return->created_at;
                $time = strlen($createdAt) >= 19 ? substr($createdAt, 11, 8) : '00:00:00';
                $rDate = substr((string) $return->return_date, 0, 10);
                $datetime = "{$rDate} {$time}";
                $rows[] = [
                    'id' => $return->id,
                    'datetime' => $datetime,
                    'date' => $rDate,
                    'time' => substr($time, 0, 5),
                    'type' => 'return',
                    'type_order' => 3,
                    'label' => 'مردود مشتريات',
                    'number' => (string) $return->return_number,
                    'debit' => round((float) $return->credit_amount + (float) $return->tax_amount, 2),
                    'credit' => 0.0,
                    'notes' => $return->notes ?: $return->reason,
                ];
            }
        }

        return $rows;
    }

    /**
     * Where the money actually went.
     *
     * Profit and cash are different questions, and a business can be plainly
     * profitable while running out of money — a sale on credit is income the
     * day it is invoiced and cash only when it is collected, and stock bought
     * for the shelf is cash gone that no income statement shows.
     *
     * Built by the direct method: every movement on cash and bank in the
     * period, classified by what sat on the other side of the entry. That is
     * possible here precisely because the ledger is complete — each cash line
     * has a counterpart naming the reason the money moved. The indirect method
     * would start from profit and work backwards, which needs judgement about
     * what is a working-capital change and what is not; reading the reason off
     * the entry needs none.
     *
     * The opening and closing balances are reported with it, because a cash
     * flow statement that does not tie the two together is a list, not a
     * statement.
     */
    public function cashFlow(Request $request): JsonResponse
    {
        [$fromDate, $toDate] = $this->period($request);

        $cashAccounts = LedgerAccount::whereIn('posting_role', ['cash', 'bank'])
            ->pluck('name', 'id');

        if ($cashAccounts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'لا توجد حسابات نقدية معرّفة في دليل الحسابات.',
                'data' => null,
            ], 422);
        }

        $ids = $cashAccounts->keys()->all();

        // Everything before the window, as one figure to open from.
        $before = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->whereIn('l.account_id', $ids)
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereDate('h.entry_date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')
            ->first();

        $opening = round((float) $before->d - (float) $before->c, 2);

        $movements = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->whereIn('l.account_id', $ids)
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
            ->select(['l.id', 'l.debit', 'l.credit', 'l.account_id', 'h.id as entry_id', 'h.entry_date', 'h.description'])
            ->get();

        // The counterpart lines of every entry that moved cash, which is what
        // says why it moved.
        $counterparts = DB::table('journal_entry_lines as l')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_entry_header_id', $movements->pluck('entry_id')->unique()->all())
            ->whereNotIn('l.account_id', $ids)
            ->select(['l.journal_entry_header_id as entry_id', 'a.type', 'a.posting_role', 'a.name',
                      'l.debit', 'l.credit'])
            ->get()
            ->groupBy('entry_id');

        $buckets = [
            'operating' => ['inflows' => [], 'outflows' => []],
            'investing' => ['inflows' => [], 'outflows' => []],
            'financing' => ['inflows' => [], 'outflows' => []],
        ];

        foreach ($movements as $line) {
            $amount = round((float) $line->debit - (float) $line->credit, 2);

            if (abs($amount) < self::EPSILON) {
                continue;
            }

            $others = $counterparts->get($line->entry_id, collect());

            // Cash moving between the till and the bank is not a flow at all —
            // the business has exactly as much money before and after.
            if ($others->isEmpty()) {
                continue;
            }

            // The largest counterpart is what the movement was for; a payment
            // that also carries a small fee is still a payment.
            $reason = $others->sortByDesc(fn ($row) => abs((float) $row->debit - (float) $row->credit))->first();

            $activity = $this->cashFlowActivity($reason);
            $direction = $amount > 0 ? 'inflows' : 'outflows';

            $label = $reason->name;
            $buckets[$activity][$direction][$label] =
                round(($buckets[$activity][$direction][$label] ?? 0) + abs($amount), 2);
        }

        $sections = [];
        $net = 0.0;

        foreach ($buckets as $activity => $sides) {
            $in = round(array_sum($sides['inflows']), 2);
            $out = round(array_sum($sides['outflows']), 2);
            $net += round($in - $out, 2);

            $sections[$activity] = [
                'inflows' => $this->cashFlowLines($sides['inflows']),
                'outflows' => $this->cashFlowLines($sides['outflows']),
                'total_in' => $in,
                'total_out' => $out,
                'net' => round($in - $out, 2),
            ];
        }

        $net = round($net, 2);
        $closing = round($opening + $net, 2);

        return response()->json([
            'success' => true,
            'message' => 'Cash flow statement retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                'accounts' => $cashAccounts->values(),
                'opening_balance' => $opening,
                'activities' => $sections,
                'net_change' => $net,
                'closing_balance' => $closing,
                // What the cash accounts actually hold now, so a statement that
                // does not tie out says so instead of being taken on trust.
                'stored_balance' => round(
                    (float) LedgerAccount::whereIn('id', $ids)->sum('balance'),
                    2
                ),
            ],
        ]);
    }

    /**
     * Which activity a cash movement belongs to, read from its counterpart.
     *
     * Financing is what the owners and lenders put in or take out; investing is
     * what the business buys to keep rather than to sell. Everything else is
     * the trading itself — which, for a business with no fixed assets and no
     * loans yet, is nearly all of it.
     */
    private function cashFlowActivity(object $counterpart): string
    {
        if ($counterpart->type === 'equity') {
            return 'financing';
        }

        if (in_array($counterpart->posting_role, ['loans_payable', 'long_term_debt'], true)) {
            return 'financing';
        }

        if (in_array($counterpart->posting_role, ['fixed_assets', 'accumulated_depreciation'], true)) {
            return 'investing';
        }

        return 'operating';
    }

    /** @param array<string,float> $rows */
    private function cashFlowLines(array $rows): array
    {
        arsort($rows);

        return collect($rows)
            ->map(fn ($amount, $label) => ['label' => $label, 'amount' => $amount])
            ->values()
            ->all();
    }

    /**
     * The value-added tax position for a period.
     *
     * Tax collected on sales is not income and tax paid on purchases is not a
     * cost: one is money held for the state, the other a claim against it, and
     * what is actually owed is the difference. Neither figure could be read off
     * this system before — the sales side posted to 2001 with nothing that
     * summed it over a period, and the purchase side had no account at all, so
     * tax paid to suppliers vanished into the value of the stock.
     *
     * Both figures come from the ledger accounts rather than from re-adding the
     * documents, so the return describes the same books every other statement
     * here does. The document totals are reported beside them as a check: when
     * the tax on the invoices of a period does not match what reached the tax
     * account, something was posted wrong, and that is worth knowing before the
     * return is filed rather than after.
     */
    public function vatReturn(Request $request): JsonResponse
    {
        [$fromDate, $toDate] = $this->period($request);

        $movement = function (string $role) use ($fromDate, $toDate): array {
            $account = LedgerAccount::where('posting_role', $role)->first();

            if (! $account) {
                return ['account' => null, 'debits' => 0.0, 'credits' => 0.0, 'amount' => 0.0];
            }

            $row = DB::table('journal_entry_lines as l')
                ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
                ->where('l.account_id', $account->id)
                ->whereNull('h.deleted_at')
                ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
                ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
                ->selectRaw('COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')
                ->first();

            $debits = round((float) $row->d, 2);
            $credits = round((float) $row->c, 2);

            return [
                'account' => ['code' => $account->code, 'name' => $account->name],
                'debits' => $debits,
                'credits' => $credits,
                // On the account's own normal side, so output tax reads as what
                // was collected and input tax as what was paid.
                'amount' => round(LedgerAccount::signedDelta($account->type, $debits, $credits), 2),
            ];
        };

        $output = $movement('tax_payable');
        $input = $movement('input_vat');
        $net = round($output['amount'] - $input['amount'], 2);

        // What the documents of the period say, independently of the ledger.
        $invoices = DB::table('invoices')
            ->where('status', '!=', 'cancelled')
            ->whereBetween(DB::raw('DATE(created_at)'), [$fromDate, $toDate])
            ->selectRaw('COUNT(*) n, COALESCE(SUM(tax),0) tax')->first();
        $invoiceTax = round((float) $invoices->tax, 2);

        $receipts = DB::table('purchase_receipts')
            ->whereBetween('receipt_date', [$fromDate, $toDate])
            ->selectRaw('COUNT(*) n, COALESCE(SUM(tax_amount),0) tax')->first();
        $receiptTax = round((float) $receipts->tax, 2);

        // A purchase return gives back the tax its receipt claimed, and posts
        // it out of input VAT. Leaving it off this side reported every period
        // with a return as not matching the ledger.
        $returns = DB::getSchemaBuilder()->hasTable('purchase_returns')
            ? DB::table('purchase_returns')
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->whereBetween('return_date', [$fromDate, $toDate])
                ->selectRaw('COUNT(*) n, COALESCE(SUM(tax_amount),0) tax')->first()
            : (object) ['n' => 0, 'tax' => 0];
        $returnTax = round((float) $returns->tax, 2);
        $netInputDocuments = round($receiptTax - $returnTax, 2);

        $revenue = $this->movementsByType(['revenue'], $fromDate, $toDate)
            ->whereIn('posting_role', ['sales_revenue', 'additional_charges_revenue'])
            ->sum(fn ($r) => (float) $r->credits - (float) $r->debits);

        return response()->json([
            'success' => true,
            'message' => 'VAT return retrieved successfully',
            'data' => [
                'period' => ['from' => $fromDate, 'to' => $toDate],
                'output_tax' => $output,
                'input_tax' => $input,
                'net' => $net,
                // Positive is owed to the authority, negative is recoverable.
                'direction' => $net >= 0 ? 'payable' : 'refundable',
                'sales_base' => round($revenue, 2),
                'documents' => [
                    'invoice_tax' => $invoiceTax,
                    'receipt_tax' => $receiptTax,
                    'purchase_return_tax' => $returnTax,
                    'net_input_tax' => $netInputDocuments,
                    'invoice_count' => (int) $invoices->n,
                    'receipt_count' => (int) $receipts->n,
                    'purchase_return_count' => (int) $returns->n,
                ],
                // A document total that disagrees with the account means
                // something did not post, or posted twice.
                'reconciliation' => [
                    'output_difference' => round($invoiceTax - $output['amount'], 2),
                    'input_difference' => round($netInputDocuments - $input['amount'], 2),
                    'output_matches' => abs($invoiceTax - $output['amount']) < self::EPSILON,
                    'input_matches' => abs($netInputDocuments - $input['amount']) < self::EPSILON,
                ],
                'months' => $this->vatByMonth($fromDate, $toDate),
            ],
        ]);
    }

    /**
     * Output, input and net tax per calendar month of the period.
     *
     * A return usually covers a quarter; which month the tax arose in is the
     * first thing to look at when the total is not what was expected. Grouped
     * in PHP so the same code runs on MySQL and SQLite.
     *
     * @return array<int,array{month:string,output:float,input:float,net:float}>
     */
    private function vatByMonth(string $fromDate, string $toDate): array
    {
        $accounts = LedgerAccount::whereIn('posting_role', ['tax_payable', 'input_vat'])->get(['id', 'type', 'posting_role']);

        $months = [];
        for ($m = \Carbon\Carbon::parse($fromDate)->startOfMonth(); $m->lte(\Carbon\Carbon::parse($toDate)); $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'output' => 0.0, 'input' => 0.0, 'net' => 0.0];
        }

        if ($accounts->isEmpty() || count($months) > 36) {
            return array_values($months);
        }

        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entry_headers as h', 'h.id', '=', 'l.journal_entry_header_id')
            ->whereIn('l.account_id', $accounts->pluck('id'))
            ->whereNull('h.deleted_at')
            ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
            ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
            ->groupBy('l.account_id', DB::raw('DATE(h.entry_date)'))
            ->selectRaw('l.account_id, DATE(h.entry_date) d, COALESCE(SUM(l.debit),0) dr, COALESCE(SUM(l.credit),0) cr')
            ->get();

        $byId = $accounts->keyBy('id');

        foreach ($rows as $row) {
            $key = substr((string) $row->d, 0, 7);
            $account = $byId[$row->account_id];
            if (! isset($months[$key])) {
                continue;
            }
            $amount = LedgerAccount::signedDelta($account->type, (float) $row->dr, (float) $row->cr);
            $side = $account->posting_role === 'tax_payable' ? 'output' : 'input';
            $months[$key][$side] = round($months[$key][$side] + $amount, 2);
        }

        foreach ($months as &$month) {
            $month['net'] = round($month['output'] - $month['input'], 2);
        }

        return array_values($months);
    }

    /**
     * How old the money owed to us — and by us — actually is.
     *
     * The one aging figure the system had lived in the analytics service, and
     * it answered a different question than the name suggested: it bucketed
     * whole invoice totals rather than what was still outstanding on them, and
     * only ever looked at invoices already past their due date, so a large
     * unpaid invoice due next week counted as nothing at all. It also produced
     * a single company-wide number, which is not something anybody can act on —
     * collection is a conversation with a particular customer.
     *
     * The reconciliation is the part that matters most. A list of who owes what
     * is only worth anything if it adds up to the receivables account in the
     * ledger; when the two disagree, one of them is wrong and the difference is
     * shown here rather than discovered at year end.
     */
    public function aging(Request $request): JsonResponse
    {
        $asOf = $this->parseDate($request->input('as_of'), now())->toDateString();

        // The per-invoice lists are most of the payload (3 MB at 50k invoices),
        // so a screen that loads them on demand can ask for `documents=0` and
        // fetch one customer's at a time from `agingDocuments`. The default is
        // unchanged: callers that never heard of the flag still get everything.
        $withDocuments = filter_var($request->input('documents', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        $receivables = $this->ageReceivables($asOf, $withDocuments);
        $payables = $this->agePayables($asOf);

        return response()->json([
            'success' => true,
            'message' => 'Aging report retrieved successfully',
            'data' => [
                'as_of' => $asOf,
                'buckets' => self::BUCKETS,
                'receivables' => $receivables,
                'payables' => $payables,
            ],
        ]);
    }

    /** Bucket keys, in the order they are meant to be read. */
    private const BUCKETS = ['current', '1_30', '31_60', '61_90', 'over_90'];

    /**
     * Which bucket a debt belongs in.
     *
     * `current` means not yet late — a debt with no due date is treated as due
     * on the day the document was raised, because the alternative is calling
     * every undated invoice current forever.
     */
    private function bucketFor(?string $dueDate, string $asOf): string
    {
        if (! $dueDate) {
            return 'current';
        }

        // Whole calendar days, due date minus as-of date. Plain date arithmetic:
        // this runs once per open document, and two Carbon parses each made the
        // aging report the slowest endpoint at volume. Both are dates, so UTC
        // midnights keep daylight-saving shifts out of the count.
        static $asOfDays = [];
        $asOfDays[$asOf] ??= intdiv((int) strtotime($asOf.' 00:00:00 UTC'), 86400);
        $dueTs = strtotime(substr($dueDate, 0, 10).' 00:00:00 UTC');
        $days = $dueTs === false ? 0 : intdiv($dueTs, 86400) - $asOfDays[$asOf];

        // A positive difference means the due date is still ahead.
        if ($days >= 0) {
            return 'current';
        }

        $overdue = abs($days);

        return match (true) {
            $overdue <= 30 => '1_30',
            $overdue <= 60 => '31_60',
            $overdue <= 90 => '61_90',
            default => 'over_90',
        };
    }

    /** @return array<string,float> an empty set of buckets */
    private function emptyBuckets(): array
    {
        return array_fill_keys(self::BUCKETS, 0.0);
    }

    /**
     * What customers still owe, per customer, aged by each invoice's own due
     * date — and checked against the receivables control account.
     *
     * @return array<string,mixed>
     */
    private function ageReceivables(string $asOf, bool $withDocuments = true): array
    {
        $invoices = $this->openInvoices($asOf);

        $parties = [];

        foreach ($invoices as $invoice) {
            $key = $invoice->customer_id ?: 0;

            $parties[$key] ??= [
                'id' => $invoice->customer_id,
                'name' => $invoice->customer_name ?: 'بدون عميل',
                'total' => 0.0,
                'buckets' => $this->emptyBuckets(),
                'document_count' => 0,
                'documents' => [],
            ];

            $amount = round((float) $invoice->due_amount, 2);
            $due = $invoice->due_date ?: (string) $invoice->created_at;
            $bucket = $this->bucketFor(substr((string) $due, 0, 10), $asOf);

            $parties[$key]['total'] = round($parties[$key]['total'] + $amount, 2);
            $parties[$key]['buckets'][$bucket] = round($parties[$key]['buckets'][$bucket] + $amount, 2);
            $parties[$key]['document_count']++;

            if ($withDocuments) {
                $parties[$key]['documents'][] = $this->agingDocument($invoice, $amount, $bucket);
            }
        }

        if (! $withDocuments) {
            foreach ($parties as &$party) {
                unset($party['documents']);
            }
            unset($party);
        }

        return $this->presentAging($parties, 'accounts_receivable');
    }

    /** Open, uncancelled invoices as of a date; one customer's when an id is given (0 = no customer). */
    private function openInvoices(string $asOf, ?int $customerId = null)
    {
        return DB::table('invoices')
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.status', '!=', 'cancelled')
            ->whereDate('invoices.created_at', '<=', $asOf)
            ->whereRaw('COALESCE(invoices.due_amount, 0) > 0.005')
            ->when($customerId !== null, fn ($q) => $customerId === 0
                ? $q->whereNull('invoices.customer_id')
                : $q->where('invoices.customer_id', $customerId))
            ->select([
                'invoices.id',
                'invoices.invoice_number',
                'invoices.due_amount',
                'invoices.due_date',
                'invoices.created_at',
                'invoices.customer_id',
                'customers.name as customer_name',
            ])
            ->get();
    }

    private function agingDocument(object $invoice, float $amount, string $bucket): array
    {
        return [
            'number' => $invoice->invoice_number,
            'date' => substr((string) $invoice->created_at, 0, 10),
            'due_date' => $invoice->due_date ? substr((string) $invoice->due_date, 0, 10) : null,
            'amount' => $amount,
            'bucket' => $bucket,
        ];
    }

    /**
     * The invoices behind one customer's aging figure, oldest debt first.
     * `party_id=0` is the "no customer" row.
     */
    public function agingDocuments(Request $request): JsonResponse
    {
        $request->validate(['party_id' => 'required|integer|min:0']);

        $asOf = $this->parseDate($request->input('as_of'), now())->toDateString();

        $documents = $this->openInvoices($asOf, (int) $request->input('party_id'))
            ->map(function ($invoice) use ($asOf) {
                $due = $invoice->due_date ?: (string) $invoice->created_at;
                $bucket = $this->bucketFor(substr((string) $due, 0, 10), $asOf);

                return $this->agingDocument($invoice, round((float) $invoice->due_amount, 2), $bucket);
            })
            ->sortBy(fn ($d) => (string) ($d['due_date'] ?: $d['date']))
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Aging documents retrieved successfully',
            'data' => ['as_of' => $asOf, 'documents' => $documents],
        ]);
    }

    /**
     * What is still owed to suppliers.
     *
     * Purchases have no per-document balance to age — a receipt records goods
     * arriving, not a payable with its own terms — so the supplier's running
     * balance is aged from the oldest receipt that is still not covered by what
     * has been paid. That is the honest reading of the data the system keeps,
     * and it is the figure the payables account has to agree with.
     *
     * @return array<string,mixed>
     */
    private function agePayables(string $asOf): array
    {
        $suppliers = DB::table('suppliers')
            ->whereRaw('COALESCE(balance, 0) > 0.005')
            ->select(['id', 'name', 'balance'])
            ->get();

        $parties = [];

        foreach ($suppliers as $supplier) {
            // The oldest receipt still standing behind the balance: payments
            // settle the oldest debt first, so what remains is the tail of the
            // ledger of receipts.
            $oldest = DB::table('purchase_receipts')
                ->where('supplier_id', $supplier->id)
                ->orderBy('receipt_date')
                ->orderBy('id')
                ->value('receipt_date');

            $amount = round((float) $supplier->balance, 2);
            $bucket = $this->bucketFor($oldest ? substr((string) $oldest, 0, 10) : null, $asOf);

            $parties[$supplier->id] = [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'total' => $amount,
                'buckets' => array_merge($this->emptyBuckets(), [$bucket => $amount]),
                'document_count' => 0,
                'documents' => [],
            ];
        }

        return $this->presentAging($parties, 'accounts_payable');
    }

    /**
     * Shapes an aging set and reconciles it against its control account.
     *
     * @param  array<int,array<string,mixed>>  $parties
     * @return array<string,mixed>
     */
    private function presentAging(array $parties, string $controlRole): array
    {
        $parties = collect($parties)->sortByDesc('total')->values();

        $totals = $this->emptyBuckets();

        foreach ($parties as $party) {
            foreach (self::BUCKETS as $bucket) {
                $totals[$bucket] = round($totals[$bucket] + $party['buckets'][$bucket], 2);
            }
        }

        $subsidiaryTotal = round($parties->sum('total'), 2);
        $control = LedgerAccount::where('posting_role', $controlRole)->first();
        $controlBalance = $control ? round((float) $control->balance, 2) : null;

        return [
            'parties' => $parties,
            'buckets' => $totals,
            'total' => $subsidiaryTotal,
            'control_account' => $control ? [
                'code' => $control->code,
                'name' => $control->name,
                'balance' => $controlBalance,
            ] : null,
            // A subsidiary list that does not add up to its control account
            // means one of the two is wrong; saying so is the whole point of
            // printing them side by side.
            'difference' => $controlBalance === null ? null : round($subsidiaryTotal - $controlBalance, 2),
            'reconciled' => $controlBalance === null
                ? null
                : abs($subsidiaryTotal - $controlBalance) < self::EPSILON,
        ];
    }

    /**
     * Whether the books and the operational records still agree with each other.
     *
     * Each module could already answer for itself — an order's detail screen
     * diagnoses that order, the income statement warns about its own period —
     * but nothing asked the question across the system. So a single storefront
     * order whose invoice never reached the ledger was invisible until someone
     * happened to open it, and the only way to find them all was a CLI command.
     *
     * Every check here is a join between two records that must match. None of
     * them writes anything; the repairs stay deliberate.
     */
    public function systemHealth(): JsonResponse
    {
        $checks = array_merge(
            $this->unpostedDocumentChecks(),
            $this->salesOrderFlowChecks(),
            $this->costingDataChecks(),
            $this->currencyChecks(),
            $this->ledgerIntegrityChecks(),
        );

        $failing = array_values(array_filter($checks, fn ($c) => $c['count'] > 0));

        return response()->json([
            'success' => true,
            'data' => [
                'checked_at' => now()->toDateTimeString(),
                'is_healthy' => $failing === [],
                'issue_count' => count($failing),
                'affected_records' => array_sum(array_column($failing, 'count')),
                'checks' => $checks,
            ],
        ]);
    }

    /** Documents that never reached the ledger. @return list<array<string, mixed>> */
    private function unpostedDocumentChecks(): array
    {
        $checks = [];

        /* ---- Documents that never reached the ledger ---- */

        $unpostedInvoices = DB::table('invoices')
            ->whereNotIn('status', ['cancelled'])
            ->where('total', '>', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entry_headers')
                ->whereColumn('journal_entry_headers.posting_key', $this->postingKeyExpression('invoice:', 'invoices.id'))
                ->whereNull('journal_entry_headers.deleted_at'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')
            ->first();

        $checks[] = $this->healthCheck(
            'unposted_invoices',
            'فواتير غير مُرحَّلة إلى دفتر الأستاذ',
            (int) $unpostedInvoices->n,
            'إيراد بقيمة ' . format_amount((float) $unpostedInvoices->amount) . ' لا يظهر في قائمة الدخل رغم إصدار فاتورته.',
            'شغّل: php artisan accounting:backfill --type=invoices --apply'
        );

        $unpostedPayments = DB::table('payments')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entry_headers')
                ->whereColumn('journal_entry_headers.posting_key', $this->postingKeyExpression('payment:', 'payments.id'))
                ->whereNull('journal_entry_headers.deleted_at'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount), 0) as amount')
            ->first();

        $checks[] = $this->healthCheck(
            'unposted_payments',
            'دفعات غير مُرحَّلة',
            (int) $unpostedPayments->n,
            'تحصيل بقيمة ' . format_amount((float) $unpostedPayments->amount) . ' لم يصل الصندوق ولم يُخفِّض ذمم العملاء في الدفاتر.',
            'شغّل: php artisan accounting:backfill --type=payments --apply'
        );

        $unpostedSupplierPayments = DB::table('supplier_payments')
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entry_headers')
                ->whereColumn('journal_entry_headers.posting_key', $this->postingKeyExpression('supplier_payment:', 'supplier_payments.id'))
                ->whereNull('journal_entry_headers.deleted_at'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount), 0) as amount')
            ->first();

        $checks[] = $this->healthCheck(
            'unposted_supplier_payments',
            'مدفوعات موردين غير مُرحَّلة',
            (int) $unpostedSupplierPayments->n,
            'صرف بقيمة '.format_amount((float) $unpostedSupplierPayments->amount).' خرج من الخزينة دون أن يُخفِّض ذمم الموردين في الدفاتر.',
            'راجع سجل مدفوعات الموردين وأعد تسجيل ما لم يُرحَّل.'
        );

        $unpostedPayrolls = DB::table('payrolls')
            ->whereIn('status', ['processed', 'paid'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entry_headers')
                ->whereColumn('journal_entry_headers.posting_key', $this->postingKeyExpression('payroll:', 'payrolls.id'))
                ->whereNull('journal_entry_headers.deleted_at'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(net_salary), 0) as amount')
            ->first();

        $checks[] = $this->healthCheck(
            'unposted_payrolls',
            'مسيرات رواتب غير مُرحَّلة',
            (int) $unpostedPayrolls->n,
            'رواتب بصافي '.format_amount((float) $unpostedPayrolls->amount).' استُحقّت ولم تظهر كمصروف في قائمة الدخل.',
            'افتح المسيرة وأعد حفظ حالتها لترحيل قيد الاستحقاق.'
        );

        return $checks;
    }

    /** Sales orders whose documents do not follow them. @return list<array<string, mixed>> */
    private function salesOrderFlowChecks(): array
    {
        $checks = [];

        /* ---- Sales orders whose documents do not follow them ---- */

        $shippedWithoutCogs = DB::table('sales_orders')
            ->whereIn('status', ['shipped', 'delivered'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entry_headers')
                ->whereColumn('journal_entry_headers.posting_key', $this->postingKeyExpression('so_cogs:', 'sales_orders.id'))
                ->whereNull('journal_entry_headers.deleted_at'))
            ->count();

        $checks[] = $this->healthCheck(
            'shipped_without_cogs',
            'طلبات شُحنت بلا قيد تكلفة',
            $shippedWithoutCogs,
            'خرجت بضاعتها من المستودع دون تسجيل تكلفتها، فمجمل الربح أعلى من حقيقته.',
            'راجع تسعير تكلفة المنتجات ثم أعد ترحيل قيود التكلفة.'
        );

        $confirmedWithoutInvoice = DB::table('sales_orders')
            ->whereNotIn('status', ['pending', 'cancelled'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('invoices')
                ->whereColumn('invoices.sales_order_id', 'sales_orders.id')
                ->where('invoices.status', '!=', 'cancelled'))
            ->count();

        $checks[] = $this->healthCheck(
            'confirmed_without_invoice',
            'طلبات مؤكدة بلا فاتورة',
            $confirmedWithoutInvoice,
            'الطلب مؤكد لكن لا توجد فاتورة، فالإيراد غير مثبت والعميل غير مدين به.',
            'افتح الطلب وأعد تأكيده لإنشاء الفاتورة.'
        );

        return $checks;
    }

    /** Data that makes the costing wrong. @return list<array<string, mixed>> */
    private function costingDataChecks(): array
    {
        $checks = [];

        /* ---- Data that makes the costing wrong ---- */

        $unpricedStocked = DB::table('warehouse_inventory')
            ->join('products', 'products.id', '=', 'warehouse_inventory.product_id')
            ->where('warehouse_inventory.quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('products.cost_price')->orWhere('products.cost_price', '<=', 0))
            ->distinct()
            ->count('products.id');

        $checks[] = $this->healthCheck(
            'products_without_cost',
            'أصناف مخزَّنة بلا سعر تكلفة',
            $unpricedStocked,
            'تُحتسب تكلفة بيعها صفراً، فيظهر هامش الربح أعلى من حقيقته وقيمة المخزون أقل.',
            'أدخل سعر تكلفة هذه الأصناف من شاشة المخزون.'
        );

        $negativeStock = DB::table('warehouse_inventory')->where('quantity', '<', 0)->count();

        $checks[] = $this->healthCheck(
            'negative_stock',
            'أرصدة مخزون سالبة',
            $negativeStock,
            'كمية أقل من صفر تعني أن إخراجاً تم دون إدخال يقابله.',
            'سجّل تسوية مخزنية من شاشة المخزون.'
        );

        return $checks;
    }

    /** Currency: the books are kept in exactly one. @return list<array<string, mixed>> */
    private function currencyChecks(): array
    {
        $checks = [];

        /* ---- Currency: the books are kept in exactly one ---- */

        $base = base_currency_code();

        $foreignDocuments = DB::table('invoices')
            ->whereNotNull('currency')
            ->where('currency', '!=', $base)
            ->count();

        $checks[] = $this->healthCheck(
            'documents_in_other_currency',
            'فواتير بعملة غير عملة الأساس',
            $foreignDocuments,
            'الدفاتر تُمسك بعملة واحدة ('.$base.') ولا يُحوَّل شيء عند الترحيل، فمبالغ هذه الفواتير أُثبتت كما هي.',
            'وحّد عملة المستندات مع عملة الأساس، أو راجع صحة مبالغ هذه الفواتير قبل الاعتماد عليها.'
        );

        return $checks;
    }

    /** The ledger's own integrity. @return list<array<string, mixed>> */
    private function ledgerIntegrityChecks(): array
    {
        $checks = [];

        /* ---- The ledger's own integrity ---- */

        $unbalanced = count($this->unbalancedEntries('1900-01-01', now()->toDateString()));

        $checks[] = $this->healthCheck(
            'unbalanced_entries',
            'قيود غير متوازنة',
            $unbalanced,
            'قيد لا تتساوى فيه المدينية والدائنية يُفسد كل تقرير مبني عليه.',
            'راجع القيود من شاشة اليومية.'
        );

        $totals = DB::table('journal_entry_lines')->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();
        $drift = round((float) $totals->d - (float) $totals->c, 2);

        $checks[] = $this->healthCheck(
            'ledger_drift',
            'اختلال إجمالي دفتر الأستاذ',
            abs($drift) > self::EPSILON ? 1 : 0,
            'فرق ' . format_amount($drift) . ' بين إجمالي المدين والدائن على مستوى الدفتر كله.',
            'ابدأ من القيود غير المتوازنة أعلاه.'
        );

        return $checks;
    }

    /**
     * A posting key built in SQL from a prefix and a column.
     *
     * `CONCAT` is MySQL's spelling and SQLite has no such function at all, so
     * every one of these checks threw "no such function: CONCAT" on the test
     * engine — which is exactly why nothing here was ever covered by a test.
     * Both engines understand their own operator, and this picks it.
     */
    private function postingKeyExpression(string $prefix, string $column): \Illuminate\Database\Query\Expression
    {
        $quoted = "'".str_replace("'", "''", $prefix)."'";

        return DB::raw(DB::getDriverName() === 'mysql'
            ? "CONCAT({$quoted}, {$column})"
            : "({$quoted} || {$column})");
    }

    /** @return array<string,mixed> */
    private function healthCheck(string $code, string $title, int $count, string $detail, string $action): array
    {
        return [
            'code' => $code,
            'title' => $title,
            'count' => $count,
            'ok' => $count === 0,
            // Only describe the problem when there is one; a passing check that
            // still explains a failure reads as a warning.
            'detail' => $count > 0 ? $detail : null,
            'action' => $count > 0 ? $action : null,
        ];
    }

    /* ------------------------------------------------------------------ */

    /** @return \Illuminate\Support\Collection<int,object> */
    private function movementsByType(array $types, string $fromDate, string $toDate)
    {
        return DB::table('ledger_accounts as a')
            ->leftJoin('journal_entry_lines as l', 'l.account_id', '=', 'a.id')
            ->leftJoin('journal_entry_headers as h', function ($join) use ($fromDate, $toDate) {
                $join->on('h.id', '=', 'l.journal_entry_header_id')
                    ->whereNull('h.deleted_at')
                    ->whereNotIn('h.status', self::UNPOSTED_STATUSES)
                    ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate]);
            })
            ->whereIn('a.type', $types)
            ->selectRaw('a.id, a.code, a.name, a.type, a.posting_role,
                         COALESCE(SUM(CASE WHEN h.id IS NULL THEN 0 ELSE l.debit END), 0) as debits,
                         COALESCE(SUM(CASE WHEN h.id IS NULL THEN 0 ELSE l.credit END), 0) as credits')
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.posting_role')
            ->orderBy('a.code')
            ->get();
    }

    /** Entries whose own lines do not add up — these break every report. */
    private function unbalancedEntries(string $fromDate, string $toDate): array
    {
        // One grouped pass over the lines. This used to be `whereHas` plus two
        // correlated `withSum` subqueries per header, hydrating every entry in
        // the window as a model just to compare two sums.
        return DB::table('journal_entry_headers as h')
            ->join('journal_entry_lines as l', 'l.journal_entry_header_id', '=', 'h.id')
            ->whereNull('h.deleted_at')
            ->whereBetween(DB::raw('DATE(h.entry_date)'), [$fromDate, $toDate])
            ->groupBy('h.id', 'h.entry_number', 'h.entry_date')
            ->havingRaw('ABS(COALESCE(SUM(l.debit),0) - COALESCE(SUM(l.credit),0)) > ?', [self::EPSILON])
            ->orderBy('h.id')
            ->selectRaw('h.id, h.entry_number, h.entry_date, COALESCE(SUM(l.debit),0) sum_debit, COALESCE(SUM(l.credit),0) sum_credit')
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'entry_number' => $h->entry_number,
                'entry_date' => $h->entry_date ? \Illuminate\Support\Carbon::parse($h->entry_date)->toDateString() : null,
                'debit' => round((float) $h->sum_debit, 2),
                'credit' => round((float) $h->sum_credit, 2),
                'difference' => round((float) $h->sum_debit - (float) $h->sum_credit, 2),
            ])
            ->values()
            ->all();
    }

    /**
     * The reporting window.
     *
     * The dates were previously passed into the query exactly as they arrived.
     * A malformed value reached MySQL as a date literal and blew up the request,
     * and a reversed range (from after to) silently produced an empty report
     * that looked like a period with no activity rather than a bad filter.
     *
     * @return array{0:string,1:string}
     */
    private function period(Request $request): array
    {
        $from = $this->parseDate($request->input('date_from'), now()->startOfYear());
        $to = $this->parseDate($request->input('date_to'), now());

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    /**
     * One date from the query string, or the fallback.
     *
     * Validated by hand against the exact shape the date pickers send.
     * `Carbon::parse` emits a PHP warning on its way to throwing and
     * `createFromFormat` throws rather than returning false, so either would
     * turn a stray query string into log noise or a 500.
     */
    private function parseDate($value, \Carbon\Carbon $fallback): \Carbon\Carbon
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
            return $fallback;
        }

        [, $year, $month, $day] = $m;

        // Rejects 2025-13-45 as well as 2025-02-30, which would otherwise roll
        // silently into the next month and shift the whole period.
        return checkdate((int) $month, (int) $day, (int) $year)
            ? \Carbon\Carbon::create((int) $year, (int) $month, (int) $day)->startOfDay()
            : $fallback;
    }
}
