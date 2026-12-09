<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use App\Models\Expense;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\JournalEntryHeader;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Sales\GoodsIssueService;
use App\Services\Sales\SalesOrderWorkflowService;
use App\Support\DocumentNumbers;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Support\BelowCostWarnings;
use RuntimeException;
use Illuminate\Database\QueryException;

class InvoiceController extends Controller
{
    /**
     * List all invoices with optional filters
     */
    public function index(Request $request): JsonResponse
    {
        try {
            // The invoices screen asks for `lean`: it shows who, how much and
            // what is owed, not the lines, and loading every line with its
            // product and variant for every row cost more than the rest. Other
            // callers (the returns picker) still get the lines.
            $query = $request->boolean('lean')
                ? Invoice::query()->with([
                    'customer:id,name,phone,email,company',
                    'salesOrder:id,order_number,assigned_employee_id',
                    // The rep column: the invoice's own rep, or its order's.
                    'assignedEmployee:id,first_name,last_name,phone',
                    'salesOrder.assignedEmployee:id,first_name,last_name,phone',
                ])->withCount('items')
                    ->withSum(['creditNotes as credited_total' => fn ($q) => $q->where('status', '!=', 'cancelled')], 'total')
                : Invoice::query()->with(['items.product', 'items.variant', 'customer']);

            $this->applySalesScope($query, $request->user());

            if ($request->filled('customer_id')) {
                $query->where('customer_id', $request->customer_id);
            }

            // The returns picker: only invoices a return can be filed against.
            if ($request->boolean('returnable')) {
                $query->returnable();
            }

            if ($request->filled('payment_method')) {
                $query->where('payment_method', $request->payment_method);
            }

            if ($request->filled('date_from')) {
                $query->whereDate('created_at', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $query->whereDate('created_at', '<=', $request->date_to);
            }

            // Raised directly at the counter, or from a sales order.
            if ($request->input('source') === 'direct') {
                $query->whereNull('sales_order_id');
            } elseif ($request->input('source') === 'order') {
                $query->whereNotNull('sales_order_id');
            }

            if ($request->filled('search')) {
                $query->whereSearch([
                    'invoice_number', 'reference', 'notes',
                    'customer.name', 'customer.phone', 'customer.company',
                    'salesOrder.order_number',
                    'items.description', 'items.product.name_ar', 'items.product.sku',
                ], $request->search);
            }

            // The cards and tab counts describe the search, before the status
            // and payment filters narrow it — they are how those are picked.
            $summary = $request->boolean('with_summary') ? $this->listSummary(clone $query) : null;

            if ($request->filled('status')) {
                // A caller narrowing to "any of these statuses" (e.g. the RMA
                // picker, which accepts confirmed or delivered invoices) sends
                // an array; every other caller still sends one status string.
                if (is_array($request->status)) {
                    $query->whereIn('status', $request->status);
                } else {
                    $query->where('status', $request->status);
                }
            }

            // Paid state is read from total, credit notes and paid — see
            // OWED_SQL — rather than the stored due column.
            $owed = self::OWED_SQL;
            match ($request->input('payment')) {
                'unpaid' => $query->where('status', '!=', Invoice::STATUS_CANCELLED)
                    ->whereRaw("{$owed} > 0.009")->where('paid_amount', '<=', 0.009),
                'partial' => $query->where('status', '!=', Invoice::STATUS_CANCELLED)
                    ->whereRaw("{$owed} > 0.009")->where('paid_amount', '>', 0.009),
                'due' => $query->where('status', '!=', Invoice::STATUS_CANCELLED)->whereRaw("{$owed} > 0.009"),
                'paid' => $query->where('status', '!=', Invoice::STATUS_CANCELLED)->whereRaw("{$owed} <= 0.009"),
                'credit' => $query->where('status', '!=', Invoice::STATUS_CANCELLED)->whereRaw("{$owed} < -0.009"),
                default => null,
            };

            // Still owed after this many days.
            if (in_array((int) $request->input('older_than'), [30, 60, 90], true)) {
                $query->where('status', '!=', Invoice::STATUS_CANCELLED)
                    ->whereRaw("{$owed} > 0.009")
                    ->where('created_at', '<', now()->startOfDay()->subDays((int) $request->input('older_than')));
            }

            $sort = in_array($request->input('sort'), ['created_at', 'total', 'invoice_number'], true)
                ? $request->input('sort')
                : 'created_at';
            if ($request->input('sort') === 'due') {
                $query->orderByRaw("({$owed}) ".($request->input('direction') === 'asc' ? 'asc' : 'desc'));
            } else {
                $query->orderBy($sort, $request->input('direction') === 'asc' ? 'asc' : 'desc');
            }
            $query->orderByDesc('id');

            $perPage = min(max((int) $request->input('per_page', 15), 1), 200);
            $invoices = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'تم جلب الفواتير بنجاح',
                'data' => [
                    'invoices' => InvoiceResource::collection($invoices->items()),
                    'summary' => $summary,
                    'pagination' => [
                        'current_page' => $invoices->currentPage(),
                        'last_page' => $invoices->lastPage(),
                        'per_page' => $invoices->perPage(),
                        'total' => $invoices->total(),
                        'has_more_pages' => $invoices->hasMorePages(),
                    ],
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في جلب الفواتير',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * What an invoice still owes, in SQL: its total, less the credit notes
     * raised against it (a return settles part of the bill without any money
     * moving), less what was paid. Negative when the customer paid more.
     */
    public const OWED_SQL = "(invoices.total - invoices.paid_amount - COALESCE((SELECT SUM(cn.total) FROM credit_notes cn WHERE cn.invoice_id = invoices.id AND cn.status != 'cancelled'), 0))";

    /**
     * Counts per status, what was billed and collected, what is still owed —
     * aged by how long it has been owed — and credits held by customers who
     * paid more than the invoice. Cancelled invoices bill nothing.
     */
    private function listSummary($query): array
    {
        $base = fn () => (clone $query)->reorder()->setEagerLoads([]);

        $byStatus = $base()->getQuery()
            ->select('status', DB::raw('COUNT(*) as n'))
            ->groupBy('status')
            ->pluck('n', 'status');

        $today = now()->startOfDay();
        $raw = self::OWED_SQL;
        $owed = "CASE WHEN {$raw} > 0.009 THEN {$raw} ELSE 0 END";
        $bucket = fn (?int $from, ?int $to) => "COALESCE(SUM(CASE WHEN {$raw} > 0.009"
            .($from !== null ? " AND invoices.created_at < '".$today->copy()->subDays($from)->toDateTimeString()."'" : '')
            .($to !== null ? " AND invoices.created_at >= '".$today->copy()->subDays($to)->toDateTimeString()."'" : '')
            ." THEN {$raw} ELSE 0 END), 0)";

        // select([]) first: the list query carries its own columns (the line
        // count), which an aggregate cannot sit beside.
        $live = $base()->where('status', '!=', Invoice::STATUS_CANCELLED)->getQuery()->select([])
            ->selectRaw('COUNT(*) as n')
            ->selectRaw('COALESCE(SUM(invoices.total), 0) as billed')
            ->selectRaw('COALESCE(SUM(CASE WHEN invoices.paid_amount < invoices.total THEN invoices.paid_amount ELSE invoices.total END), 0) as collected')
            ->selectRaw("COALESCE(SUM({$owed}), 0) as outstanding")
            ->selectRaw("SUM(CASE WHEN {$raw} > 0.009 THEN 1 ELSE 0 END) as outstanding_count")
            ->selectRaw($bucket(null, 30).' as age_0_30')
            ->selectRaw($bucket(30, 60).' as age_31_60')
            ->selectRaw($bucket(60, 90).' as age_61_90')
            ->selectRaw($bucket(90, null).' as age_90_plus')
            ->first();

        $credit = $base()->where('status', '!=', Invoice::STATUS_CANCELLED)->whereRaw("{$raw} < -0.009")->getQuery()->select([])
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(-1 * {$raw}), 0) as amount")
            ->first();

        $statuses = array_keys(Invoice::TRANSITIONS);

        return [
            'total' => (int) $byStatus->sum(),
            'by_status' => collect($statuses)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all(),
            'billed' => round((float) $live->billed, 2),
            'collected' => round((float) $live->collected, 2),
            'outstanding' => round((float) $live->outstanding, 2),
            'outstanding_count' => (int) $live->outstanding_count,
            'aging' => [
                '0_30' => round((float) $live->age_0_30, 2),
                '31_60' => round((float) $live->age_31_60, 2),
                '61_90' => round((float) $live->age_61_90, 2),
                '90_plus' => round((float) $live->age_90_plus, 2),
            ],
            'credit' => round((float) $credit->amount, 2),
            'credit_count' => (int) $credit->n,
        ];
    }

    /**
     * Create a new invoice with items
     */
    /**
     * Moves the customer's account after an invoice is raised.
     *
     * The invoice itself creates the receivable; a payment taken at the same
     * time immediately clears part (or all) of it. Both are recorded, because
     * they are two different facts: what was sold, and what was collected.
     *
     * Invoices converted from a sales order are skipped for the receivable
     * side — SalesOrderController already added the order total to the balance
     * when the order was placed, and charging it again would double the debt.
     *
     * @return array{payment: ?Payment, customer_balance: ?float}
     */
    private function settleCustomerAccount(Invoice $invoice, float $paidAmount, ?string $method): array
    {
        $customer = $invoice->customer_id ? Customer::find($invoice->customer_id) : null;

        // A walk-in sale has no account to charge, but the cash it took is
        // still real: without a payment the ledger kept the sale in
        // receivables and never recorded the cash.
        if ($customer && !$invoice->sales_order_id) {
            $customer->updateBalance((float) $invoice->total);
        }

        $payment = null;

        if ($paidAmount > 0) {
            $payment = Payment::create([
                'payment_number' => DocumentNumbers::format('payment', Payment::max('id') + 1),
                'invoice_id' => $invoice->id,
                'customer_id' => $customer?->id,
                // The invoice's payment method describes how this money arrived;
                // `transfer` is what the invoice calls a bank transfer.
                'payment_method' => match ($method) {
                    'card' => Payment::METHOD_CARD,
                    'transfer' => Payment::METHOD_BANK_TRANSFER,
                    'check' => Payment::METHOD_CHECK,
                    default => Payment::METHOD_CASH,
                },
                'status' => Payment::STATUS_COMPLETED,
                'amount' => $paidAmount,
                'payment_date' => now()->toDateString(),
                'reference' => $invoice->invoice_number,
                'notes' => 'دفعة عند إنشاء الفاتورة ' . $invoice->invoice_number,
                'created_by' => auth()->id(),
            ]);

            $customer?->updateBalance(-$paidAmount);
        }

        return [
            'payment' => $payment,
            'customer_balance' => $customer ? round((float) $customer->fresh()->balance, 5) : null,
        ];
    }

    /** "floor drain - 4\"" for a variant line, the product's name otherwise. */
    private function lineName(Product $product, ?ProductVariant $variant): string
    {
        $name = $product->name_ar ?? $product->name_en ?? 'منتج غير معروف';

        return $variant ? $variant->displayName($name) : $name;
    }

    /**
     * Moves each variant line's own stock count with the goods.
     *
     * Warehouse stock is per product and moves through the issue and return
     * above. A variant's count follows only the lines that stock actually left
     * for — those with an issue movement under this invoice's key — so a line
     * whose issue failed, or an invoice raised by a sales order (whose
     * shipment moved the goods and the count), is left alone.
     *
     * @param  int  $direction  -1 as goods leave, +1 as they come back
     */
    private function moveVariantCounts(Invoice $invoice, string $keyPrefix, int $direction): void
    {
        $lines = $invoice->items()->whereNotNull('product_variant_id')->get();

        if ($lines->isEmpty()) {
            return;
        }

        $issued = StockMovement::whereIn(
            'movement_key',
            $lines->map(fn ($line) => $keyPrefix.':'.$invoice->id.':item:'.$line->id)->all()
        )->where('movement_type', StockMovement::TYPE_OUT)->pluck('movement_key')->flip();

        foreach ($lines as $line) {
            if ($issued->has($keyPrefix.':'.$invoice->id.':item:'.$line->id)) {
                ProductVariant::adjustStockCount((int) $line->product_variant_id, $direction * $line->baseQuantity());
            }
        }
    }

    /**
     * Turns a shortage report into something a screen can point at.
     *
     * @param  list<array{product_id:int, warehouse_id:int, required:int, available:int, shortfall:int}>  $shortages
     * @return list<array<string, mixed>>
     */
    private function describeShortages(array $shortages): array
    {
        $products = Product::whereIn('id', array_column($shortages, 'product_id'))->get()->keyBy('id');
        $warehouses = Warehouse::whereIn('id', array_column($shortages, 'warehouse_id'))->get()->keyBy('id');

        return array_map(function (array $row) use ($products, $warehouses) {
            $product = $products->get($row['product_id']);

            return $row + [
                'product_name' => $product?->name_ar ?: ($product?->name_en ?: ('#'.$row['product_id'])),
                'sku' => $product?->sku,
                'warehouse_name' => $warehouses->get($row['warehouse_id'])?->name ?? ('#'.$row['warehouse_id']),
            ];
        }, $shortages);
    }

    /**
     * What the discount and the tax come to, from whichever of the two ways the
     * caller expressed them.
     *
     * The invoice screen asks for rates, because that is how a discount is
     * agreed and how a tax is set — but the ledger posts money, and every
     * report already reads `invoices.discount` and `invoices.tax` as figures.
     * So a rate decides the figure here, on the server's own subtotal, and both
     * are stored: the figure the books need, and the rate it was struck at.
     *
     * A rate, when sent, wins over the matching amount outright. The two cannot
     * be reconciled if they disagree, and the rate is the one the seller chose.
     *
     * Tax applies to what is actually being charged for the goods, so it is
     * taken after the discount, not before it. Discounting 10% and taxing 5%
     * on 1,000 is 900 + 45, not 900 + 50.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: float, 1: float, 2: float|null, 3: float|null}
     *         [tax, discount, taxPercent, discountPercent]
     */
    private function resolveCharges(array $validated, float $subtotal): array
    {
        $taxPercent = isset($validated['tax_percent']) ? (float) $validated['tax_percent'] : null;
        $discountPercent = isset($validated['discount_percent']) ? (float) $validated['discount_percent'] : null;

        $discount = $discountPercent !== null
            ? round(max(0, $subtotal) * $discountPercent / 100, 5)
            : round((float) ($validated['discount'] ?? 0), 5);

        // A fixed discount cannot take off more than the goods are worth. Left
        // alone it would only be hidden by the total's floor at zero, while
        // the stored discount — and the revenue the ledger is told about —
        // stayed wrong. A rate is already capped at 100% by validation.
        if ($discountPercent === null && $discount - max(0, $subtotal) > 0.005) {
            throw ValidationException::withMessages([
                'discount' => [sprintf(
                    'مبلغ الخصم (%s) أكبر من مجموع المنتجات (%s).',
                    number_format($discount, 2),
                    number_format(max(0, $subtotal), 2)
                )],
            ]);
        }

        $tax = $taxPercent !== null
            ? round(max(0, $subtotal - $discount) * $taxPercent / 100, 5)
            : (float) ($validated['tax'] ?? 0);

        return [$tax, $discount, $taxPercent, $discountPercent];
    }

    public function store(Request $request, GoodsIssueService $goods): JsonResponse
    {
        try {
            $validated = $this->validateStoreRequest($request);

            // A rep invoices their own customers only (a walk-in sale has none).
            if (isset($validated['customer_id'])) {
                $this->ensureServesCustomer($request, (int) $validated['customer_id']);
            }

            // A rep's sale is credited to the rep, whatever the request says.
            $repEmployeeId = $request->user()?->isSalesScoped() ? $request->user()->employee?->id : null;
            if ($repEmployeeId) {
                $validated['assigned_employee_id'] = $repEmployeeId;
            }

            // Otherwise, left unset, it goes to the rep who serves the customer.
            if (empty($validated['assigned_employee_id']) && ! empty($validated['customer_id'])) {
                $validated['assigned_employee_id'] = Customer::find($validated['customer_id'])?->defaultSalesRepId();
            }

            [$itemsData, $subtotal] = $this->buildSaleLines($validated, $goods);

            if ($refusal = $this->shortageRefusal($itemsData, $goods)) {
                return $refusal;
            }

            // Calculate totals
            [$tax, $discount, $taxPercent, $discountPercent] = $this->resolveCharges($validated, $subtotal);
            
            // Calculate expenses total
            $expensesTotal = 0;
            if (isset($validated['expenses']) && is_array($validated['expenses'])) {
                $expensesTotal = collect($validated['expenses'])->sum('amount');
            }
            
            $total = $subtotal + $tax - $discount + $expensesTotal;
            if ($total < 0) $total = 0;

            // Persist the charges that were folded into the total. Leaving this
            // unrecorded is what made subtotal + tax - discount fall short of
            // total, and it left the ledger crediting less revenue than it
            // debited receivables.
            $additionalCharges = round($expensesTotal, 5);

            $paidAmount = round((float) ($validated['paid_amount'] ?? 0), 5);

            // A walk-in sale has no account to carry a balance: it is paid in
            // full or not made.
            if (empty($validated['customer_id']) && $paidAmount + 0.005 < round($total, 5)) {
                return response()->json([
                    'success' => false,
                    'message' => 'البيع لزبون نقدي يتطلب تسديد كامل المبلغ، أو اختر عميلاً للبيع الآجل',
                    'errors' => ['paid_amount' => ['البيع لزبون نقدي يتطلب تسديد كامل المبلغ']],
                ], 422);
            }

            // A credit sale past the customer's limit needs a manager's approval.
            if ($creditRefusal = app(\App\Services\Sales\CreditLimitGuard::class)->check(
                isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
                round($total - $paidAmount, 5),
                $request->user(),
                $request->boolean('override_credit_limit'),
                'فاتورة جديدة'
            )) {
                return response()->json([
                    'success' => false,
                    'code' => 'credit_limit_exceeded',
                    'message' => $creditRefusal,
                    'errors' => ['customer_id' => [$creditRefusal]],
                ], 422);
            }

            // The header's warehouse, when every line agrees on one. A sale
            // split across warehouses (see items.*.warehouse_id) has no single
            // warehouse to report at the header level, so it stays null rather
            // than picking one line arbitrarily — Warehouse::invoices() and
            // reports that filter by warehouse_id rely on this being either
            // right or absent, never a guess.
            $lineWarehouseIds = collect($itemsData)->pluck('warehouse_id')->filter()->unique();
            $headerWarehouseId = $lineWarehouseIds->count() === 1 ? $lineWarehouseIds->first() : null;

            // Generate invoice number
            $invoice = new Invoice();
            $invoiceNumber = $invoice->generateInvoiceNumber();

            [$invoice, $createdExpenses, $settlement, $stockWarnings] = $this->persistInvoice(
                $validated, $itemsData, $invoiceNumber, $subtotal, $tax, $discount, $taxPercent,
                $discountPercent, $additionalCharges, $total, $paidAmount, $headerWarehouseId, $goods
            );

            // Feed the general ledger. Posting is idempotent and balanced or it
            // throws, so a ledger problem must not silently swallow a saved
            // invoice — it is reported alongside the successful creation.
            $postingError = $this->postInvoiceToLedger($invoice, $settlement, $createdExpenses);

            return response()->json([
                'success' => true,
                'message' => 'تم إنشاء الفاتورة بنجاح',
                'data' => new InvoiceResource($invoice->fresh()->load('items.product', 'items.variant')),
                'settlement' => [
                    'total' => round($total, 5),
                    'paid' => $paidAmount,
                    // Positive: still owed by the customer. Negative: overpaid,
                    // so they now hold credit with us.
                    'remaining' => round($total - $paidAmount, 5),
                    'payment_number' => $settlement['payment']?->payment_number,
                    'customer_balance' => $settlement['customer_balance'],
                ],
                'accounting_warning' => $postingError,
                'inventory_warnings' => $stockWarnings ?: null,
                'warnings' => BelowCostWarnings::forLines($invoice->items) ?: null,
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في التحقق من البيانات',
                'data' => null,
                'errors' => $e->errors(),
            ], 422);
        } catch (RuntimeException $e) {
            // A sale that cannot name its source — no warehouse chosen and more
            // than one to choose from, or none set up at all. That is something
            // the seller can fix, so it is stated plainly rather than dressed up
            // as a server fault.
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في إنشاء الفاتورة',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /** A 422 naming the short lines when the shelves cannot cover the sale, else null. */
    private function shortageRefusal(array $itemsData, GoodsIssueService $goods): ?JsonResponse
    {
        /*
         * Refuse a sale the shelves cannot cover, before anything is written.
         *
         * The previous behaviour was to save the invoice and issue the stock
         * with `allow_negative`, which drove the warehouse below zero and
         * left a document claiming goods that were not there. A negative
         * shelf is not a smaller number — it is a record that has stopped
         * describing anything, and it corrupts every valuation and reorder
         * decision that reads it afterwards.
         */
        $shortages = $goods->shortagesFor(array_map(
            fn (array $line) => [
                'product_id' => (int) $line['product_id'],
                // In base units: two boxes of twelve need 24 on the shelf.
                'quantity' => (int) $line['quantity'] * (int) $line['unit_multiplier'],
                'warehouse_id' => (int) $line['warehouse_id'],
            ],
            $itemsData
        ));

        if ($shortages === []) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'المخزون لا يغطي هذا البيع في المستودعات المحددة.',
            // Named per product and warehouse so the screen can point at
            // the exact line rather than making the seller hunt for it.
            'data' => ['shortages' => $this->describeShortages($shortages)],
        ], 422);
    }

        /*
         * Everything that has to exist together, or not at all.
         *
         * The header, its lines, the delivery charges raised with it and the
         * customer's settlement were written as separate statements with no
         * transaction around them. A failure part-way through the item loop
         * left a saved invoice whose stored subtotal and total had been
         * computed from lines that were never written — a document that
         * disagreed with itself, and a receivable posted for an amount
         * nothing on the invoice added up to.
         *
         * Stock issuing and ledger posting stay outside on purpose. Both
         * already swallow their own failures into warnings, because the
         * deliberate design here is that a bookkeeping problem must not
         * discard an invoice the user has successfully created.
         */
    private function persistInvoice(array $validated, array $itemsData, string $invoiceNumber, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $paidAmount, $headerWarehouseId, GoodsIssueService $goods): array
    {
        return DB::transaction(function () use ($validated, $itemsData, $invoiceNumber, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $paidAmount, $headerWarehouseId, $goods) {
            $invoice = $this->createInvoiceWithItems($validated, $itemsData, $invoiceNumber, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $paidAmount, $headerWarehouseId);

            $createdExpenses = $this->createInvoiceExpenses($invoice, $validated['expenses'] ?? null);

            $stockWarnings = $this->issueInvoiceStock($invoice, $goods);

            // Settle the customer's account.
            //
            // The sale puts the whole total on their receivable, then whatever
            // they actually paid comes straight back off it. Netting the two
            // instead of recording both would lose the payment entirely — there
            // would be no cash movement anywhere in the books.
            $settlement = $this->settleCustomerAccount($invoice, $paidAmount, $validated['payment_method'] ?? null);

            return [$invoice, $createdExpenses, $settlement, $stockWarnings];
        });
    }

    /** Validates a new invoice. @return array<string, mixed> */
    private function validateStoreRequest(Request $request): array
    {
        return $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'items' => 'required|array|min:1',
            // Who made the sale. Optional — a counter sale has no rep.
            'assigned_employee_id' => 'nullable|integer|exists:employees,id',
            'items.*.product_id' => 'required|integer|exists:products,id',
            // One size or colour of the product. Stock is counted per
            // product; the line keeps the variant and is named for it.
            'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:500',
            'items.*.product_unit_id' => 'nullable|integer|exists:product_units,id',
            // Where each line is taken from. Optional only so an install
            // with a single warehouse need not repeat itself; with more
            // than one, GoodsIssueService refuses to guess.
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'tax' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            // The rates the seller typed. When either is sent it decides
            // the figure above, which is then ignored — see
            // resolveCharges(). Capped at 100: a discount cannot take off
            // more than the whole of the goods, and a tax that doubles them
            // is a typo, not a rate.
            'tax_percent' => 'nullable|numeric|min:0|max:100',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            // What the customer handed over. Anything short of the total
            // stays on their account as a receivable; anything over leaves
            // them in credit.
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string|in:cash,card,transfer,check',
            'notes' => 'nullable|string|max:2000',
            'status' => 'nullable|string|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'expenses' => 'nullable|array',
            'expenses.*.description' => 'required_with:expenses|string|max:255',
            'expenses.*.amount' => 'required_with:expenses|numeric|min:0',
            'expenses.*.category' => 'nullable|string|in:shipping,packaging,handling,other',
            'expenses.*.status' => 'nullable|string|in:pending,paid,approved,rejected',
            'expenses.*.notes' => 'nullable|string|max:1000',
        ], [
            'items.required' => 'يجب إضافة منتج واحد على الأقل',
            'items.min' => 'يجب إضافة منتج واحد على الأقل',
            'items.*.product_id.required' => 'معرف المنتج مطلوب',
            'items.*.product_id.exists' => 'المنتج غير موجود',
            'items.*.quantity.required' => 'الكمية مطلوبة',
            'items.*.quantity.min' => 'الكمية يجب أن تكون على الأقل 1',
            'items.*.unit_price.required' => 'السعر مطلوب',
            'items.*.unit_price.min' => 'السعر يجب أن يكون 0 أو أكثر',
            'payment_method.in' => 'طريقة الدفع غير صالحة',
            'status.in' => 'الحالة غير صالحة',
        ]);
    }

    /**
     * Prices the sale's lines, resolving each one's product, unit, variant and
     * source warehouse.
     *
     * @return array{0: list<array<string, mixed>>, 1: float|int} lines and subtotal
     */
    private function buildSaleLines(array $validated, GoodsIssueService $goods): array
    {
        // Fetch all products to get their names
        $productIds = collect($validated['items'])->pluck('product_id')->unique()->toArray();
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
        $variants = ProductVariant::forLines($validated['items']);

        // Fetch all product units if any
        $unitIds = collect($validated['items'])->pluck('product_unit_id')->filter()->unique()->toArray();
        $units = ProductUnit::whereIn('id', $unitIds)->get()->keyBy('id');

        // Calculate subtotal from items
        $subtotal = 0;
        $itemsData = [];

        foreach ($validated['items'] as $item) {
            $product = $products->get($item['product_id']);

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'المنتج غير موجود: ' . $item['product_id'],
                ], 422);
            }

            $unitPrice = (float) $item['unit_price'];
            $quantity = (int) $item['quantity'];
            $totalPrice = $unitPrice * $quantity;

            // Get unit info if provided
            $unit = null;
            $unitName = null;
            $unitMultiplier = 1;
            $unitId = null;

            if (!empty($item['product_unit_id'])) {
                $unit = $units->get($item['product_unit_id']);
                // The unit decides how much stock the line moves, so one
                // that belongs to another product is dropped, not trusted.
                if ($unit && (int) $unit->product_id === (int) $item['product_id']) {
                    $unitId = $unit->id;
                    $unitName = $unit->name;
                    $unitMultiplier = ProductUnit::stockFactorOf($unit->base_unit_multiplier);
                }
            }

            // Where this line comes off the shelf. Named per line so a sale
            // can draw a fast-moving item from the branch and the rest from
            // the main store — and so the cost entry can credit the holding
            // the goods actually left.
            $lineWarehouseId = $goods->requireWarehouse(
                $item['warehouse_id'] ?? ($validated['warehouse_id'] ?? null)
            );

            $variant = $variants->get((int) ($item['product_variant_id'] ?? 0));

            $itemsData[] = [
                'product_id' => $item['product_id'],
                'product_variant_id' => $variant?->id,
                'warehouse_id' => $lineWarehouseId,
                'product_name' => $this->lineName($product, $variant),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'notes' => $item['notes'] ?? null,
                'product_unit_id' => $unitId,
                'unit_name' => $unitName,
                'unit_multiplier' => $unitMultiplier,
                // Kept beside the line for the issue below; not a column.
                '_unit_cost' => (float) ($product->cost_price ?? 0),
            ];

            $subtotal += $totalPrice;
        }

        return [$itemsData, $subtotal];
    }

    /** Writes the invoice header and its lines. Runs inside store()'s transaction. */
    private function createInvoiceWithItems(array $validated, array $itemsData, string $invoiceNumber, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $paidAmount, $headerWarehouseId): Invoice
    {
        // Create invoice
        $invoice = Invoice::create([
            'invoice_number' => $invoiceNumber,
            'customer_id' => $validated['customer_id'] ?? null,
            'assigned_employee_id' => $validated['assigned_employee_id'] ?? null,
            'warehouse_id' => $headerWarehouseId,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'discount' => $discount,
            'tax_percent' => $taxPercent,
            'discount_percent' => $discountPercent,
            'additional_charges' => $additionalCharges,
            'total' => $total,
            'paid_amount' => $paidAmount,
            'due_amount' => max(0, round($total - $paidAmount, 5)),
            'payment_method' => $validated['payment_method'] ?? Invoice::PAYMENT_CASH,
            'status' => $validated['status'] ?? Invoice::STATUS_PENDING,
            'notes' => $validated['notes'] ?? null,
            'created_by' => auth()->check() ? auth()->id() : null,
            'paid_at' => ($validated['status'] ?? null) === Invoice::STATUS_DELIVERED ? now() : null,
        ]);

        // Create invoice items
        foreach ($itemsData as $itemData) {
            $itemData['invoice_id'] = $invoice->id;
            // Carried alongside the line for the stock issue, not a column.
            unset($itemData['_unit_cost']);
            InvoiceItem::create($itemData);
    }

        return $invoice;
    }

    /**
     * Creates the delivery charges raised with the invoice.
     *
     * @return list<Expense> to be posted to the ledger once the transaction commits
     */
    private function createInvoiceExpenses(Invoice $invoice, mixed $expenses): array
    {
        // Create expenses if provided.
        //
        // These are two separate economic events and both belong in the
        // books: the customer is billed for delivery (revenue, already in
        // the invoice entry) and the carrier has to be paid (a cost). Only
        // ExpenseController used to post these, so charges added through
        // the invoice form never reached the ledger at all.
        $createdExpenses = [];
        if (is_array($expenses)) {
            foreach ($expenses as $expense) {
                if (!empty($expense['description']) && (float) ($expense['amount'] ?? 0) > 0) {
                    $createdExpenses[] = Expense::create([
                        'expense_number' => DocumentNumbers::format('expense', ((int) Expense::max('id')) + 1),
                        'invoice_id' => $invoice->id,
                        'sales_order_id' => $invoice->sales_order_id,
                        'customer_id' => $invoice->customer_id,
                        'description' => $expense['description'],
                        'amount' => (float) $expense['amount'],
                        'category' => $expense['category'] ?? 'other',
                        'expense_date' => now(),
                        'status' => $expense['status'] ?? Expense::STATUS_PENDING,
                        'notes' => $expense['notes'] ?? null,
                        'created_by' => auth()->check() ? auth()->id() : null,
                        // The books' own currency: a literal here made the
                        // expense claim a currency nobody had configured.
                        'currency' => base_currency_code(),
                        'exchange_rate' => 1.0000,
                    ]);
                }
            }
    }

        return $createdExpenses;
    }

    /**
     * Takes the invoice's goods off their shelves and posts their cost.
     *
     * @return list<string> warnings; a failure here never discards the saved sale
     */
    private function issueInvoiceStock(Invoice $invoice, GoodsIssueService $goods): array
    {
        /*
         * Take the goods off the named shelf, and tell the ledger what they
         * cost, in one step.
         *
         * Both halves were wrong before. The issue passed no warehouse, so
         * it fell through to "whichever warehouse has the lowest id" and
         * drew every sale from there regardless of where the goods were —
         * driving that one negative while the real one stayed full. And no
         * cost entry was posted at all, so every invoice raised here
         * overstated gross profit by the entire cost of the goods.
         *
         * `GoodsIssueService` is the same code the sales-order shipment
         * uses. Sharing it is the point: two copies of "move stock and post
         * its cost" is how the two paths end up disagreeing about margin.
         */
        $stockWarnings = [];

        try {
            $issued = $goods->issueAndPostCost(
                lines: $invoice->items()->get()->map(fn ($line) => [
                    'product_id' => (int) $line->product_id,
                    'product_variant_id' => $line->product_variant_id ? (int) $line->product_variant_id : null,
                    'quantity' => $line->baseQuantity(),
                    'warehouse_id' => (int) $line->warehouse_id,
                    'unit_cost' => (float) ($line->product?->cost_price ?? 0),
                    // Keyed per line, so a retry is a no-op rather than a
                    // second withdrawal.
                    'movement_key' => 'invoice:'.$invoice->id.':item:'.$line->id,
                ])->all(),
                postingKey: 'invoice_cogs:'.$invoice->id,
                label: 'فاتورة '.$invoice->invoice_number,
                reference: $invoice,
                currency: $invoice->currency,
                reason: 'بيع - فاتورة '.$invoice->invoice_number,
                movementReference: 'invoice',
                movementSource: $invoice->id,
            );

            $this->recordLineCosts($invoice, $issued['cost_by_key'] ?? []);
            $this->moveVariantCounts($invoice, 'invoice', -1);
        } catch (\Throwable $e) {
            // Coverage was checked before the invoice was written, so this
            // is an unexpected failure rather than a routine shortfall. It
            // is surfaced instead of discarding a saved sale.
            $stockWarnings[] = $e->getMessage();
            report($e);
    }

        return $stockWarnings;
    }

    /**
     * Feeds the general ledger. Posting is idempotent and balanced or it throws;
     * a ledger problem is returned as a warning rather than discarding the invoice.
     *
     * @return string|null the error message, if posting failed
     */
    private function postInvoiceToLedger(Invoice $invoice, array $settlement, array $createdExpenses): ?string
    {
        $postingError = null;
        $ledger = app(\App\Services\Accounting\LedgerPostingService::class);
        try {
            $ledger->postInvoice($invoice);
            if ($settlement['payment']) {
                $ledger->postPayment($settlement['payment']);
            }
            foreach ($createdExpenses as $createdExpense) {
                $ledger->postExpense($createdExpense);
            }
        } catch (\Throwable $e) {
            $postingError = $e->getMessage();
            report($e);
    }

        return $postingError;
    }

    /**
     * Show a single invoice with items
     */
    public function show(Invoice $invoice): JsonResponse
    {
        try {
            $user = auth()->user();
            if ($user && method_exists($user, 'isSalesScoped') && $user->isSalesScoped()) {
                $employee = $user->employee;
                $isOwner = ((int) $invoice->created_by === (int) $user->id) ||
                           ($employee && (int) $invoice->assigned_employee_id === (int) $employee->id);
                if (! $isOwner) {
                    return response()->json([
                        'success' => false,
                        'message' => 'غير مصرح لك بعرض هذه الفاتورة',
                    ], 403);
                }
            }

            $invoice->load('items.product', 'items.variant', 'expenses', 'customer', 'salesOrder', 'user', 'payments', 'assignedEmployee', 'warehouse');
            app(\App\Services\Sales\SalesOrderWorkflowService::class)->nameLinesFromOrder($invoice);

            return response()->json([
                'success' => true,
                'message' => 'تم جلب الفاتورة بنجاح',
                'data' => new InvoiceResource($invoice),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في جلب الفاتورة',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update an invoice with items
     */
    public function update(Request $request, Invoice $invoice, GoodsIssueService $goods): JsonResponse
    {
        // Filled by the re-issue below when a shelf cannot cover the edited
        // lines. The refusal has to travel out through the rollback, so it is
        // read again in the catch rather than returned from inside it.
        $shortages = [];

        try {
            $validated = $this->validateUpdateRequest($request);

            // A rep invoices their own customers only; an invoice already on
            // someone else's customer can still be edited if it stays there.
            if (isset($validated['customer_id']) && (int) $validated['customer_id'] !== (int) $invoice->customer_id) {
                $this->ensureServesCustomer($request, (int) $validated['customer_id']);
            }

            // A cancelled invoice has had its goods returned and its entries
            // reversed; rewriting its lines would issue stock and post a sale
            // for a document that says it is void.
            if ($invoice->status === Invoice::STATUS_CANCELLED) {
                return response()->json([
                    'success' => false,
                    'message' => 'الفاتورة ملغاة ولا يمكن تعديلها. أنشئ فاتورة جديدة بدلاً منها.',
                ], 422);
            }

            // The status goes through the same rules as the status endpoint.
            // Saving the form with "cancelled" used to relabel the invoice and
            // nothing else: goods off the shelf, sale still in the books.
            $requestedStatus = $validated['status'] ?? null;
            if ($requestedStatus !== null && $requestedStatus !== $invoice->status) {
                if ($refusal = $this->statusRefusal($invoice, $requestedStatus)) {
                    return response()->json(['success' => false, 'message' => $refusal], 422);
                }

                if ($requestedStatus === Invoice::STATUS_CANCELLED) {
                    $this->cancelInvoice($invoice, $goods);

                    return response()->json([
                        'success' => true,
                        'message' => 'أُلغيت الفاتورة: أُعيدت الكميات إلى مستودعاتها وعُكست القيود المحاسبية.',
                        'data' => new InvoiceResource($invoice->refresh()->load('items.product', 'items.variant')),
                    ]);
                }
            }

            // Only process items if they are provided
            if (isset($validated['items'])) {
                [$itemsData, $subtotal] = $this->buildEditedLines($validated, $invoice);

                // Calculate totals
                [$tax, $discount, $taxPercent, $discountPercent] = $this->resolveCharges($validated, $subtotal);
                
                // Calculate expenses total
                $expensesTotal = 0;
                if (isset($validated['expenses']) && is_array($validated['expenses'])) {
                    $expensesTotal = collect($validated['expenses'])->sum('amount');
                }
                
                $total = $subtotal + $tax - $discount + $expensesTotal;
                if ($total < 0) $total = 0;

                // Folded into the total on creation and never on edit, which
                // left subtotal + tax - discount short of total and the ledger
                // crediting less revenue than it debited receivables.
                $additionalCharges = round($expensesTotal, 5);

                // The sale as the books currently have it. The correction
                // posted at the end is the difference between this and what
                // the edit leaves behind.
                $before = [
                    'total' => (float) $invoice->total,
                    'tax' => (float) $invoice->tax,
                    'charges' => (float) ($invoice->additional_charges ?? 0),
                ];

                // See store(): a sale split across warehouses has no single
                // warehouse to report at the header, so it stays null.
                $lineWarehouseIds = collect($itemsData)->pluck('warehouse_id')->filter()->unique();
                $headerWarehouseId = $lineWarehouseIds->count() === 1 ? $lineWarehouseIds->first() : null;

                // A cancelled invoice has already given its goods back and had
                // its entries reversed. Re-issuing against it would take the
                // stock out again for a sale that is not happening.
                $settles = $invoice->status !== Invoice::STATUS_CANCELLED
                    && ($validated['status'] ?? $invoice->status) !== Invoice::STATUS_CANCELLED;

                $this->applyItemEdit($invoice, $itemsData, $validated, $goods, $settles, $before, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $headerWarehouseId, $shortages);
            } else {
                // Update invoice without items (status only update)
                $invoice->update([
                    'customer_id' => $validated['customer_id'] ?? $invoice->customer_id,
                    'payment_method' => $validated['payment_method'] ?? $invoice->payment_method,
                    'status' => $validated['status'] ?? $invoice->status,
                    'notes' => $validated['notes'] ?? $invoice->notes,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث الفاتورة بنجاح',
                'data' => new InvoiceResource($invoice->load('items.product', 'items.variant', 'expenses')),
                'warnings' => BelowCostWarnings::forLines($invoice->items) ?: null,
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في التحقق من البيانات',
                'data' => null,
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            // The edit was refused because a shelf could not cover it, and the
            // rollback has already put the invoice back as it was. Named per
            // product and warehouse, as creation does, so the screen can point
            // at the line rather than making the seller hunt for it.
            if ($shortages !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'المخزون لا يغطي هذا البيع في المستودعات المحددة.',
                    'data' => ['shortages' => $this->describeShortages($shortages)],
                ], 422);
            }

            return response()->json([
                'success' => false,
                'message' => 'خطأ في تحديث الفاتورة',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /** Validates an invoice edit. @return array<string, mixed> */
    private function validateUpdateRequest(Request $request): array
    {
        return $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'items' => 'nullable|array|min:1',
            'items.*.product_id' => 'required_with:items|integer|exists:products,id',
            'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.unit_price' => 'required_with:items|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:500',
            'items.*.product_unit_id' => 'nullable|integer|exists:product_units,id',
            // Accepted here as it is on creation. The client has always
            // sent it; this end never read it, so every edit silently
            // stripped the warehouse off every line — losing the record of
            // which shelf the goods left, which is the only thing tying a
            // line to the stock movement that filled it.
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'tax' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            // The rates the seller typed. When either is sent it decides
            // the figure above, which is then ignored — see
            // resolveCharges(). Capped at 100: a discount cannot take off
            // more than the whole of the goods, and a tax that doubles them
            // is a typo, not a rate.
            'tax_percent' => 'nullable|numeric|min:0|max:100',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'payment_method' => 'nullable|string|in:cash,card,transfer,check',
            'notes' => 'nullable|string|max:2000',
            'status' => 'nullable|string|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'expenses' => 'nullable|array',
            'expenses.*.description' => 'required_with:expenses|string|max:255',
            'expenses.*.amount' => 'required_with:expenses|numeric|min:0',
            'expenses.*.category' => 'nullable|string|in:shipping,packaging,handling,other',
            'expenses.*.status' => 'nullable|string|in:pending,paid,approved,rejected',
            'expenses.*.notes' => 'nullable|string|max:1000',
        ], [
            'items.required' => 'يجب إضافة منتج واحد على الأقل',
            'items.min' => 'يجب إضافة منتج واحد على الأقل',
            'items.*.product_id.required' => 'معرف المنتج مطلوب',
            'items.*.product_id.exists' => 'المنتج غير موجود',
            'items.*.quantity.required' => 'الكمية مطلوبة',
            'items.*.quantity.min' => 'الكمية يجب أن تكون على الأقل 1',
            'items.*.unit_price.required' => 'السعر مطلوب',
            'items.*.unit_price.min' => 'السعر يجب أن يكون 0 أو أكثر',
        ]);
    }

    /**
     * Prices an edited invoice's lines; a line without a warehouse keeps the
     * invoice's own.
     *
     * @return array{0: list<array<string, mixed>>, 1: float|int} lines and subtotal
     */
    private function buildEditedLines(array $validated, Invoice $invoice): array
    {
        // Fetch all products to get their names
        $productIds = collect($validated['items'])->pluck('product_id')->unique()->toArray();
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
        $variants = ProductVariant::forLines($validated['items']);

        // Fetch all product units if any
        $unitIds = collect($validated['items'])->pluck('product_unit_id')->filter()->unique()->toArray();
        $units = ProductUnit::whereIn('id', $unitIds)->get()->keyBy('id');

        // Calculate subtotal from items
        $subtotal = 0;
        $itemsData = [];

        foreach ($validated['items'] as $item) {
            $product = $products->get($item['product_id']);

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'المنتج غير موجود: ' . $item['product_id'],
                ], 422);
            }

            $unitPrice = (float) $item['unit_price'];
            $quantity = (int) $item['quantity'];
            $totalPrice = $unitPrice * $quantity;

            // Get unit info if provided
            $unit = null;
            $unitName = null;
            $unitMultiplier = 1;
            $unitId = null;

            if (!empty($item['product_unit_id'])) {
                $unit = $units->get($item['product_unit_id']);
                if ($unit && (int) $unit->product_id === (int) $item['product_id']) {
                    $unitId = $unit->id;
                    $unitName = $unit->name;
                    $unitMultiplier = ProductUnit::stockFactorOf($unit->base_unit_multiplier);
                }
            }

            $variant = $variants->get((int) ($item['product_variant_id'] ?? 0));

            $itemsData[] = [
                'product_id' => $item['product_id'],
                'product_variant_id' => $variant?->id,
                'warehouse_id' => $item['warehouse_id'] ?? $invoice->warehouse_id,
                'product_name' => $this->lineName($product, $variant),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'notes' => $item['notes'] ?? null,
                'product_unit_id' => $unitId,
                'unit_name' => $unitName,
                'unit_multiplier' => $unitMultiplier,
            ];

            $subtotal += $totalPrice;
        }

        return [$itemsData, $subtotal];
    }

    /** Reverses the invoice's old expenses in the ledger and recreates them from the edit. */
    private function replaceInvoiceExpenses(Invoice $invoice, mixed $expenses): void
    {
        $ledger = app(\App\Services\Accounting\LedgerPostingService::class);

        foreach ($invoice->expenses()->get() as $oldExpense) {
            try {
                $ledger->reverseFor($oldExpense->postingKey());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $invoice->expenses()->delete();

        if (! is_array($expenses)) {
            return;
        }

        foreach ($expenses as $expense) {
            if (empty($expense['description']) || (float) ($expense['amount'] ?? 0) <= 0) {
                continue;
            }

            $newExpense = Expense::create([
                'expense_number' => DocumentNumbers::format('expense', ((int) Expense::max('id')) + 1),
                'invoice_id' => $invoice->id,
                'sales_order_id' => $invoice->sales_order_id,
                'customer_id' => $invoice->customer_id,
                'description' => $expense['description'],
                'amount' => (float) $expense['amount'],
                'category' => $expense['category'] ?? 'other',
                'expense_date' => now(),
                'status' => $expense['status'] ?? Expense::STATUS_PENDING,
                'notes' => $expense['notes'] ?? null,
                'created_by' => auth()->check() ? auth()->id() : null,
                'currency' => base_currency_code(),
                'exchange_rate' => 1.0000,
            ]);

            try {
                $ledger->postExpense($newExpense);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /*
     * Everything the edit touches, or none of it.
     *
     * Editing used to rewrite the rows and stop there: the goods
     * stayed off the shelves in the quantities first rung up, and
     * the ledger went on carrying the original revenue, receivable
     * and cost. Changing a quantity therefore left the invoice, the
     * warehouse and the books each describing a different sale, and
     * nothing anywhere said so.
     *
     * So the goods that actually left come back, the edited lines
     * are issued in their place, and the books are told the
     * difference. Unlike creation, none of this is allowed to fail
     * into a warning: an edit that cannot be settled must leave the
     * invoice exactly as it was rather than half-applied.
     */
    private function applyItemEdit(Invoice $invoice, array $itemsData, array $validated, GoodsIssueService $goods, bool $settles, array $before, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $headerWarehouseId, array &$shortages): void
    {
        DB::transaction(function () use ($invoice, $itemsData, $validated, $goods, $settles, $before, $subtotal, $tax, $discount, $taxPercent, $discountPercent, $additionalCharges, $total, $headerWarehouseId, &$shortages) {
            // Put back exactly what left, at what it cost when it left, and
            // dated so it returns to its own place in the queue.
            $returned = $settles ? $this->returnIssuedGoods($invoice, $goods) : ['cost_by_warehouse' => []];

            // The rewritten lines start uncosted. Where the edit
            // settles, the reissue below measures them again; where it does
            // not — a cancelled invoice, whose goods are already back — no
            // issue stands behind them, and the report saying so is more
            // use than a figure carried over from a sale that was undone.
            $invoice->items()->delete();
            foreach ($itemsData as $itemData) {
                $itemData['invoice_id'] = $invoice->id;
                InvoiceItem::create($itemData);
            }

            $invoice->update([
                'customer_id' => $validated['customer_id'] ?? $invoice->customer_id,
                'warehouse_id' => $headerWarehouseId,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount' => $discount,
                'tax_percent' => $taxPercent,
                'discount_percent' => $discountPercent,
                'additional_charges' => $additionalCharges,
                'total' => $total,
                'due_amount' => max(0, round($total - (float) $invoice->paid_amount, 5)),
                'payment_method' => $validated['payment_method'] ?? $invoice->payment_method,
                'status' => $validated['status'] ?? $invoice->status,
                'notes' => $validated['notes'] ?? $invoice->notes,
            ]);

            if ($settles) {
                // Checked after the return, so the units this invoice is
                // giving back count towards covering what it now asks for.
                $shortages = $goods->shortagesFor(array_map(
                    fn (array $line) => [
                        'product_id' => (int) $line['product_id'],
                        'quantity' => (int) $line['quantity'] * (int) $line['unit_multiplier'],
                        'warehouse_id' => (int) $line['warehouse_id'],
                    ],
                    $itemsData
                ));

                if ($shortages !== []) {
                    // Unwinds the return and the rewritten lines with it.
                    throw new RuntimeException('المخزون لا يغطي هذا البيع في المستودعات المحددة.');
                }

                $this->resettleGoods($invoice, $goods, $returned['cost_by_warehouse']);
                $this->correctInvoicePosting($invoice, $before);
            }

            $this->replaceInvoiceExpenses($invoice, $validated['expenses'] ?? null);
        });
    }

    /**
     * Writes what the goods actually cost onto the lines that sold them.
     *
     * The cost comes out of the FIFO layers the issue consumed, so it is what
     * this sale really took off the shelf rather than what the catalogue says
     * the product costs today. Recording it here is what lets profit be
     * reported from the invoice itself, and keeps that figure fixed once the
     * document is closed — re-pricing a product afterwards no longer rewrites
     * the margin of every sale it ever appeared in.
     *
     * @param  array<string,array{quantity:int, cost:float}>  $costByKey
     */
    private function recordLineCosts(Invoice $invoice, array $costByKey): void
    {
        if ($costByKey === []) {
            return;
        }

        foreach ($invoice->items()->get() as $line) {
            $issued = $costByKey['invoice:'.$invoice->id.':item:'.$line->id] ?? null;

            if ($issued === null) {
                continue;
            }

            $quantity = (int) ($issued['quantity'] ?: $line->baseQuantity());
            $cost = round((float) $issued['cost'], 5);

            $line->forceFill([
                'total_cost' => $cost,
                // Per unit sold, like unit_price — the movement counts base units.
                'unit_cost' => $quantity > 0 ? round($cost / $quantity * $line->stockFactor(), 5) : 0,
            ])->save();
        }
    }

    /**
     * Puts back what this invoice actually took, ready for it to be reissued.
     *
     * Driven by the stock movements rather than the invoice lines, because
     * those are what really happened: a line whose issue failed at the time
     * moved nothing, and returning goods against it would credit the warehouse
     * with units it never gave up. Each return is dated as the goods first
     * arrived, so they go back to their own place in the FIFO queue and a
     * reissue of the same units takes the same batch at the same cost.
     *
     * @return array{cost: float, cost_by_warehouse: array<int,float>}
     */
    private function returnIssuedGoods(Invoice $invoice, GoodsIssueService $goods): array
    {
        $lines = $invoice->items()->get();

        // The sizes whose goods come back get their counts back with them.
        $this->moveVariantCounts($invoice, 'invoice', +1);

        if ($lines->isEmpty()) {
            return ['cost' => 0.0, 'cost_by_warehouse' => []];
        }

        $issued = StockMovement::whereIn(
            'movement_key',
            $lines->map(fn ($line) => 'invoice:'.$invoice->id.':item:'.$line->id)->all()
        )->where('movement_type', StockMovement::TYPE_OUT)->get()->keyBy('movement_key');

        $returns = [];

        foreach ($lines as $line) {
            $movement = $issued->get('invoice:'.$invoice->id.':item:'.$line->id);

            if (! $movement) {
                continue;
            }

            $returns[] = [
                'product_id' => (int) $movement->product_id,
                'product_variant_id' => $line->product_variant_id ? (int) $line->product_variant_id : null,
                'quantity' => (int) $movement->quantity,
                'warehouse_id' => (int) $movement->warehouse_id,
                'unit_cost' => (float) $movement->unit_cost,
                'received_at' => $movement->created_at,
                // Line ids are never reused, so this is unique however many
                // times the invoice is edited.
                'movement_key' => 'invoice_edit:'.$invoice->id.':item:'.$line->id,
            ];
        }

        return $returns === []
            ? ['cost' => 0.0, 'cost_by_warehouse' => []]
            : $goods->returnGoods($returns, 'تعديل فاتورة '.$invoice->invoice_number, 'تعديل بيع - فاتورة '.$invoice->invoice_number);
    }

    /**
     * Issues the edited lines and tells the books what the cost did.
     *
     * The issue posts nothing itself: the original cost entry stands, and what
     * is recorded here is the difference between what the goods cost then and
     * what they cost now, warehouse by warehouse.
     *
     * @param  array<int,float>  $returnedByWarehouse  what came back, per warehouse
     */
    private function resettleGoods(Invoice $invoice, GoodsIssueService $goods, array $returnedByWarehouse): void
    {
        $issued = $goods->issueAndPostCost(
            lines: $invoice->items()->get()->map(fn ($line) => [
                'product_id' => (int) $line->product_id,
                'product_variant_id' => $line->product_variant_id ? (int) $line->product_variant_id : null,
                'quantity' => $line->baseQuantity(),
                'warehouse_id' => (int) $line->warehouse_id,
                'unit_cost' => (float) ($line->product?->cost_price ?? 0),
                'movement_key' => 'invoice:'.$invoice->id.':item:'.$line->id,
            ])->all(),
            postingKey: 'invoice_cogs:'.$invoice->id,
            label: 'فاتورة '.$invoice->invoice_number,
            reference: $invoice,
            currency: $invoice->currency,
            reason: 'بيع - فاتورة '.$invoice->invoice_number,
            movementReference: 'invoice',
            movementSource: $invoice->id,
            // The correction below says what changed; posting the whole cost
            // again would state it twice.
            postCost: false,
        );

        $this->recordLineCosts($invoice, $issued['cost_by_key'] ?? []);
        $this->moveVariantCounts($invoice, 'invoice', -1);

        $delta = $issued['cost_by_warehouse'];

        foreach ($returnedByWarehouse as $warehouseId => $cost) {
            $delta[$warehouseId] = ($delta[$warehouseId] ?? 0) - $cost;
        }

        app(LedgerPostingService::class)->postCostOfGoodsSoldCorrection(
            key: $this->correctionKey($invoice, 'invoice_cogs_adjust'),
            deltaByWarehouse: $delta,
            label: 'فاتورة '.$invoice->invoice_number,
            reference: $invoice,
            currency: $invoice->currency,
        );
    }

    /**
     * Records what the edit did to the sale itself — the receivable, the
     * revenue, the charges and the tax — and to the customer's account.
     *
     * @param  array{total: float, tax: float, charges: float}  $before
     */
    private function correctInvoicePosting(Invoice $invoice, array $before): void
    {
        $invoice->refresh();

        $after = [
            'total' => (float) $invoice->total,
            'tax' => (float) $invoice->tax,
            'charges' => (float) ($invoice->additional_charges ?? 0),
        ];

        // The customer owes the difference, or is owed it. Skipped for an
        // invoice raised from a sales order, which is where its balance was
        // accounted for — the same condition creation settles under.
        $difference = round($after['total'] - $before['total'], 5);

        if (abs($difference) >= 0.000005 && ! $invoice->sales_order_id && $invoice->customer_id) {
            Customer::find($invoice->customer_id)?->updateBalance($difference);
        }

        app(LedgerPostingService::class)->postInvoiceCorrection(
            invoice: $invoice,
            key: $this->correctionKey($invoice, 'invoice_adjust'),
            before: $before,
            after: $after,
        );
    }

    /**
     * A key for the next correction on this invoice.
     *
     * Numbered from what is already posted rather than from a counter on the
     * invoice, so it stays right however the document got here — and so an
     * edit that is rolled back leaves no gap behind it.
     */
    private function correctionKey(Invoice $invoice, string $prefix): string
    {
        $posted = JournalEntryHeader::where('posting_key', 'like', $prefix.':'.$invoice->id.':%')->count();

        return $prefix.':'.$invoice->id.':'.($posted + 1);
    }

    /**
     * Move an invoice along its stages, or cancel it.
     *
     * Moves are limited to Invoice::TRANSITIONS. This used to take any status
     * from any status, so a cancelled sale could be set back to delivered —
     * with its goods still returned and its entries still reversed — and
     * "delivered" stamped the invoice as paid whatever had been collected.
     */
    public function updateStatus(Request $request, Invoice $invoice, GoodsIssueService $goods): JsonResponse
    {
        try {
            $validated = $request->validate([
                'status' => 'required|string|in:pending,confirmed,processing,shipped,delivered,cancelled',
            ], [
                'status.required' => 'الحالة مطلوبة',
                'status.in' => 'الحالة غير صالحة',
            ]);

            $newStatus = $validated['status'];

            // Asking for the status it already has changes nothing — and a
            // second cancel must not return the goods a second time.
            if ($invoice->status === $newStatus) {
                return response()->json([
                    'success' => true,
                    'message' => 'تم تحديث حالة الفاتورة بنجاح',
                    'data' => new InvoiceResource($invoice->load('items.product', 'items.variant')),
                ]);
            }

            if ($refusal = $this->statusRefusal($invoice, $newStatus)) {
                return response()->json(['success' => false, 'message' => $refusal], 422);
            }

            if ($newStatus === Invoice::STATUS_CANCELLED) {
                $this->cancelInvoice($invoice, $goods);
            } else {
                $invoice->update(['status' => $newStatus]);
            }

            return response()->json([
                'success' => true,
                'message' => $newStatus === Invoice::STATUS_CANCELLED
                    ? 'أُلغيت الفاتورة: أُعيدت الكميات إلى مستودعاتها وعُكست القيود المحاسبية.'
                    : 'تم تحديث حالة الفاتورة بنجاح',
                'data' => new InvoiceResource($invoice->refresh()->load('items.product', 'items.variant')),
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في التحقق من البيانات',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في تحديث حالة الفاتورة',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /** Why this status change cannot happen, or null when it can. */
    private function statusRefusal(Invoice $invoice, string $newStatus): ?string
    {
        // An order's invoice follows the order: its stages, its stock and its
        // cancellation are the order's to move. Changed here, the order would
        // go on saying one thing and its invoice another.
        if ($invoice->sales_order_id) {
            return 'هذه الفاتورة تابعة لطلب بيع؛ تُدار مراحلها وإلغاؤها من الطلب نفسه.';
        }

        if ($invoice->status === Invoice::STATUS_CANCELLED) {
            return 'الفاتورة ملغاة ولا يمكن إعادة تفعيلها. أنشئ فاتورة جديدة بدلاً منها.';
        }

        // A return already reversed the sale (revenue, receivable, refund);
        // cancelling on top of it reversed it a second time.
        if ($newStatus === Invoice::STATUS_CANCELLED
            && $invoice->creditNotes()->where('status', '!=', 'cancelled')->exists()) {
            return 'على الفاتورة إشعار دائن (مرتجع) قائم؛ لا يمكن إلغاؤها فوقه.';
        }

        if (! $invoice->canMoveTo($newStatus)) {
            return $invoice->status === Invoice::STATUS_DELIVERED && $newStatus === Invoice::STATUS_CANCELLED
                ? 'سُلّمت البضاعة؛ أعدها عبر مرتجع مبيعات بدلاً من إلغاء الفاتورة.'
                : 'لا يمكن نقل الفاتورة من هذه الحالة إلى الحالة المطلوبة.';
        }

        return null;
    }

    /**
     * Cancelling has to undo what the sale did, not merely relabel it: the
     * goods go back to the shelves they left, the cost, revenue and
     * receivable are reversed, and the customer's running balance loses the
     * amount the invoice added to it.
     *
     * The customer's payment is deliberately *not* reversed. The cash
     * genuinely moved; reversing only the sale leaves the payment standing
     * against a receivable that no longer exists, so the customer's account
     * shows a credit — which is exactly what they hold: a refund owed to them.
     * Paying it back is a separate, deliberate act.
     */
    private function cancelInvoice(Invoice $invoice, GoodsIssueService $goods): void
    {
        DB::transaction(function () use ($invoice, $goods) {
            // Movement keys differ from the issue's, or the return would be
            // read as a repeat of it and skipped.
            $goods->returnAndReverseCost(
                lines: $invoice->items()->with('product')->get()->map(fn ($line) => [
                    'product_id' => (int) $line->product_id,
                    'product_variant_id' => $line->product_variant_id ? (int) $line->product_variant_id : null,
                    'quantity' => $line->baseQuantity(),
                    'warehouse_id' => (int) $line->warehouse_id,
                    'unit_cost' => (float) ($line->product?->cost_price ?? 0),
                    'movement_key' => 'invoice_cancel:'.$invoice->id.':item:'.$line->id,
                ])->all(),
                postingKey: 'invoice_cogs:'.$invoice->id,
                label: 'إلغاء فاتورة '.$invoice->invoice_number,
                reason: 'إلغاء بيع - فاتورة '.$invoice->invoice_number,
            );

            $this->moveVariantCounts($invoice, 'invoice', +1);

            app(LedgerPostingService::class)->reverseFor('invoice:'.$invoice->id);

            // settleCustomerAccount() added the total when the invoice was
            // raised; nothing took it off again, so a cancelled sale stayed on
            // the customer's balance for good.
            if (! $invoice->sales_order_id) {
                Customer::find($invoice->customer_id)?->updateBalance(-1 * (float) $invoice->total);
            }

            // Nothing is owed on a cancelled sale; any payment stays as credit.
            $invoice->update(['status' => Invoice::STATUS_CANCELLED, 'paid_at' => null, 'due_amount' => 0]);
        });
    }

    /**
     * Delete an invoice
     */
    public function destroy(Invoice $invoice): JsonResponse
    {
        // Deleting a live invoice left its goods off the shelf, its revenue and
        // receivable in the ledger and its amount on the customer's balance,
        // with no document behind any of them. Cancelling undoes all of that;
        // only a cancelled invoice with no money against it can then go.
        if ($invoice->status !== Invoice::STATUS_CANCELLED) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف فاتورة قائمة. ألغِها أولاً لتُعاد البضاعة وتُعكس القيود.',
            ], 422);
        }

        if ($invoice->payments()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'على الفاتورة دفعات مسجّلة؛ تبقى الفاتورة الملغاة سجلاً لها.',
            ], 422);
        }

        try {
            $invoice->delete();

            return response()->json([
                'success' => true,
                'message' => 'تم حذف الفاتورة بنجاح',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في حذف الفاتورة',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get invoice statistics summary
     */
    public function summary(): JsonResponse
    {
        try {
            $base = Invoice::query();
            $this->applySalesScope($base, auth()->user());

            // Revenue calculation based on status
            $revenueToday = (clone $base)->whereDate('created_at', today())
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('status', '!=', Invoice::STATUS_PENDING)
                ->sum('total');
            
            $revenueWeek = (clone $base)->whereDate('created_at', '>=', now()->startOfWeek())
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('status', '!=', Invoice::STATUS_PENDING)
                ->sum('total');
            
            $revenueMonth = (clone $base)->whereDate('created_at', '>=', now()->startOfMonth())
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('status', '!=', Invoice::STATUS_PENDING)
                ->sum('total');
            
            $revenueTotal = (clone $base)->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('status', '!=', Invoice::STATUS_PENDING)
                ->sum('total');

            // Total invoices (all statuses)
            $totalToday = (clone $base)->whereDate('created_at', today())->sum('total');
            $totalWeek = (clone $base)->whereDate('created_at', '>=', now()->startOfWeek())->sum('total');
            $totalMonth = (clone $base)->whereDate('created_at', '>=', now()->startOfMonth())->sum('total');
            $totalAll = (clone $base)->sum('total');

            // Count statistics
            $countToday = (clone $base)->whereDate('created_at', today())->count();
            $countWeek = (clone $base)->whereDate('created_at', '>=', now()->startOfWeek())->count();
            $countMonth = (clone $base)->whereDate('created_at', '>=', now()->startOfMonth())->count();
            $countTotal = (clone $base)->count();

            // Status breakdown
            $pendingToday = (clone $base)->where('status', Invoice::STATUS_PENDING)
                ->whereDate('created_at', today())
                ->sum('total');
            
            $confirmedToday = (clone $base)->where('status', Invoice::STATUS_CONFIRMED)
                ->whereDate('created_at', today())
                ->sum('total');
            
            $processingToday = (clone $base)->where('status', Invoice::STATUS_PROCESSING)
                ->whereDate('created_at', today())
                ->sum('total');
            
            $shippedToday = (clone $base)->where('status', Invoice::STATUS_SHIPPED)
                ->whereDate('created_at', today())
                ->sum('total');
            
            $deliveredToday = (clone $base)->where('status', Invoice::STATUS_DELIVERED)
                ->whereDate('created_at', today())
                ->sum('total');
            
            $cancelledToday = (clone $base)->where('status', Invoice::STATUS_CANCELLED)
                ->whereDate('created_at', today())
                ->sum('total');

            return response()->json([
                'success' => true,
                'message' => 'تم جلب الإحصائيات بنجاح',
                'data' => [
                    'revenue' => [
                        'today' => (float) $revenueToday,
                        'week' => (float) $revenueWeek,
                        'month' => (float) $revenueMonth,
                        'total' => (float) $revenueTotal,
                    ],
                    'total_sales' => [
                        'today' => (float) $totalToday,
                        'week' => (float) $totalWeek,
                        'month' => (float) $totalMonth,
                        'total' => (float) $totalAll,
                    ],
                    'count' => [
                        'today' => (int) $countToday,
                        'week' => (int) $countWeek,
                        'month' => (int) $countMonth,
                        'total' => (int) $countTotal,
                    ],
                    'today_breakdown' => [
                        'pending' => (float) $pendingToday,
                        'confirmed' => (float) $confirmedToday,
                        'processing' => (float) $processingToday,
                        'shipped' => (float) $shippedToday,
                        'delivered' => (float) $deliveredToday,
                        'cancelled' => (float) $cancelledToday,
                    ],
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في جلب الإحصائيات',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * The invoice's lines as a purchase order, for the purchase screen to open
     * prefilled — "buy in what this invoice sold". Nothing is written.
     */
    public function purchaseDraft(Invoice $invoice, SalesOrderWorkflowService $workflow): JsonResponse
    {
        if ($invoice->status === Invoice::STATUS_CANCELLED) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة ملغاة — لا حاجة لشراء بنودها.',
                'data' => null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $workflow->invoicePurchaseDraft($invoice),
        ]);
    }

    /**
     * Confines an invoice query to the signed-in user's own sales when they are
     * a sales rep or restricted employee.
     */
    private function applySalesScope($query, ?User $user): void
    {
        $user = $user ?? auth()->user();
        if (! $user || ! method_exists($user, 'isSalesScoped') || ! $user->isSalesScoped()) {
            return;
        }

        $employee = $user->employee;
        $query->where(function ($q) use ($user, $employee) {
            if ($employee) {
                $q->where('invoices.assigned_employee_id', $employee->id)
                  ->orWhere('invoices.created_by', $user->id);
            } else {
                $q->where('invoices.created_by', $user->id);
            }
        });
    }

    private function ensureServesCustomer(Request $request, int $customerId): void
    {
        if (! $request->user()?->servesCustomer($customerId)) {
            throw ValidationException::withMessages([
                'customer_id' => 'هذا العميل غير مسند إليك. يمكنك إنشاء فواتير لعملائك فقط.',
            ]);
        }
    }
}
