<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Services\Sales\SalesOrderWorkflowService;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Quote;
use App\Models\SalesOrder;
use App\Models\SalesOrderStatusHistory;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\DocumentNumbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuoteController extends Controller
{
    /** What the list and the drawer need of a quote, and nothing heavier. */
    private const RELATIONS = [
        'customer:id,name,phone,company',
        'creator:id,name',
        'approver:id,name',
        'salesOrder:id,quote_id,order_number,status',
    ];

    public function index(Request $request)
    {
        $query = Quote::query()
            ->visibleTo($request->user())
            ->with(self::RELATIONS)
            ->withCount('items');

        // The search and the customer and date filters shape the cards too, so
        // they say what the table below them is made of. The status and
        // validity filters do not: the cards are how you pick one.
        $this->applyScope($query, $request);
        $summary = $this->summary(clone $query);

        if (in_array($request->input('approval_status'), [Quote::APPROVAL_PENDING, Quote::APPROVAL_APPROVED, Quote::APPROVAL_REJECTED], true)) {
            $query->where('approval_status', $request->approval_status);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } elseif ($request->boolean('open')) {
            // Draft and sent together: everything still in play.
            $query->whereIn('status', Quote::EDITABLE_STATUSES);
        }

        match ($request->input('validity')) {
            // Still open, but the date it was good until has gone.
            'lapsed' => $query->whereIn('status', Quote::EDITABLE_STATUSES)
                ->whereDate('valid_until', '<', today()),
            // Open, and running out within the week.
            'expiring' => $query->whereIn('status', Quote::EDITABLE_STATUSES)
                ->whereDate('valid_until', '>=', today())
                ->whereDate('valid_until', '<=', today()->addDays(7)),
            default => null,
        };

        // Accepted quotes that never became an order are work left undone.
        if ($request->filled('converted')) {
            $request->boolean('converted') ? $query->has('salesOrder') : $query->doesntHave('salesOrder');
        }

        $sort = in_array($request->input('sort'), ['total', 'valid_until', 'created_at', 'quote_number'], true)
            ? $request->input('sort')
            : 'created_at';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $direction)->orderByDesc('id');

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $quotes = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Quotes retrieved successfully',
            'data' => [
                'quotes' => collect($quotes->items())->map(fn (Quote $quote) => $this->present($quote))->all(),
                'summary' => $summary,
                'pagination' => [
                    'current_page' => $quotes->currentPage(),
                    'last_page' => $quotes->lastPage(),
                    'per_page' => $quotes->perPage(),
                    'total' => $quotes->total(),
                    'has_more_pages' => $quotes->hasMorePages(),
                ],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateQuote($request);
        $this->ensureOwnCustomer((int) $validated['customer_id']);
        $lines = $this->buildLines($validated['items']);
        $totals = $this->totals($lines, $validated);

        $quote = DB::transaction(function () use ($validated, $lines, $totals) {
            $quote = Quote::create([
                'quote_number' => Quote::nextNumber(),
                'customer_id' => $validated['customer_id'],
                'status' => Quote::STATUS_DRAFT,
                'valid_until' => $validated['valid_until'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'created_by' => auth()->id(),
            ] + $totals + $this->approvalOnSave());

            foreach ($lines as $line) {
                $quote->items()->create($line);
            }

            return $quote;
        });

        $this->notifyApproversIfPending($quote);

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء عرض السعر بنجاح',
            'data' => $this->loadFull($quote),
        ], 201);
    }

    public function show(Quote $quote)
    {
        $this->authorizeQuote($quote);

        return response()->json([
            'success' => true,
            'message' => 'Quote retrieved successfully',
            'data' => $this->loadFull($quote),
        ]);
    }

    public function update(Request $request, Quote $quote)
    {
        $this->authorizeQuote($quote);

        // Once accepted, rejected or lapsed, the quote is what the customer
        // answered to; rewriting it would change the record of that answer.
        if (! in_array($quote->status, Quote::EDITABLE_STATUSES, true) || $quote->salesOrder()->exists()) {
            return $this->refuse('لا يمكن تعديل عرض السعر إلا وهو مسودة أو مرسل. أعده إلى مسودة أولاً.', 422);
        }

        $validated = $this->validateQuote($request);
        // Only a change of customer is checked: a quote a rep already wrote
        // for someone else's customer stays theirs to revise.
        if ((int) $validated['customer_id'] !== (int) $quote->customer_id) {
            $this->ensureOwnCustomer((int) $validated['customer_id']);
        }
        $lines = $this->buildLines($validated['items']);
        $totals = $this->totals($lines, $validated);

        // Header totals are derived from the lines, and the lines are cleared
        // before being rewritten — so both have to land together or the quote
        // is left describing items it no longer has.
        DB::transaction(function () use ($quote, $validated, $lines, $totals) {
            // Status moves only through updateStatus(), where the transition
            // rules live; a full save must not slip one past them.
            // Changed prices or lines need approving again.
            $quote->update([
                'customer_id' => $validated['customer_id'],
                'valid_until' => $validated['valid_until'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
            ] + $totals + $this->approvalOnSave());

            $quote->items()->delete();
            foreach ($lines as $line) {
                $quote->items()->create($line);
            }
        });

        $this->notifyApproversIfPending($quote->refresh());

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث عرض السعر بنجاح',
            'data' => $this->loadFull($quote),
        ]);
    }

    /**
     * Change only the workflow status of a quote.
     *
     * update() rewrites the whole quote, so it cannot be used to move a quote
     * from draft to sent. Moves are limited to Quote::TRANSITIONS.
     */
    public function updateStatus(Request $request, Quote $quote)
    {
        $this->authorizeQuote($quote);

        $validated = $request->validate([
            'status' => 'required|in:draft,sent,accepted,rejected,expired',
        ]);
        $status = $validated['status'];

        if ($quote->status === $status) {
            return response()->json([
                'success' => true,
                'message' => 'تم تحديث حالة عرض السعر بنجاح',
                'data' => $this->loadFull($quote),
            ]);
        }

        if ($quote->salesOrder()->exists()) {
            return $this->refuse('تحوّل عرض السعر إلى طلب بيع، فلا تتغير حالته.', 422);
        }

        if (in_array($status, Quote::NEEDS_APPROVAL, true) && ! $quote->isApproved()) {
            return $this->refuse('يجب اعتماد عرض السعر من المدير قبل إرساله للعميل.', 422);
        }

        if (! $quote->canMoveTo($status)) {
            return $this->refuse('لا يمكن نقل عرض السعر من هذه الحالة إلى الحالة المطلوبة.', 422);
        }

        // A customer cannot accept an offer that no longer stands. Extend the
        // validity first, so the order is made at prices that were still on offer.
        if ($status === Quote::STATUS_ACCEPTED && $quote->valid_until && $quote->valid_until->lt(today())) {
            return $this->refuse('انتهت صلاحية عرض السعر. مدّد تاريخ الصلاحية قبل قبوله.', 422);
        }

        $quote->update(['status' => $status]);

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث حالة عرض السعر بنجاح',
            'data' => $this->loadFull($quote),
        ]);
    }

    public function destroy(Quote $quote)
    {
        $this->authorizeQuote($quote);

        // The order keeps a link back to the quote it came from; deleting the
        // quote would leave the order with no record of what was offered.
        if ($quote->salesOrder()->exists()) {
            return $this->refuse('لا يمكن حذف عرض سعر تحوّل إلى طلب بيع.', 422);
        }

        $quote->delete();

        return response()->json([
            'success' => true,
            'message' => 'تم حذف عرض السعر بنجاح',
            'data' => null,
        ]);
    }

    /**
     * A new draft with the same customer and lines — the usual start for a
     * revised offer or a repeat customer.
     */
    public function duplicate(Quote $quote)
    {
        $this->authorizeQuote($quote);
        $this->ensureOwnCustomer((int) $quote->customer_id);

        $quote->load('items');

        // The copy is good for as long as the original was, counted from today.
        $validFor = $quote->valid_until
            ? max(1, (int) $quote->created_at->copy()->startOfDay()->diffInDays($quote->valid_until, false))
            : null;

        $copy = DB::transaction(function () use ($quote, $validFor) {
            $copy = Quote::create([
                'quote_number' => Quote::nextNumber(),
                'customer_id' => $quote->customer_id,
                'status' => Quote::STATUS_DRAFT,
                'valid_until' => $validFor ? today()->addDays($validFor) : null,
                'subtotal' => $quote->subtotal,
                'tax' => $quote->tax,
                'discount' => $quote->discount,
                'total' => $quote->total,
                'notes' => $quote->notes,
                'terms' => $quote->terms,
                'created_by' => auth()->id(),
            ] + $this->approvalOnSave());

            foreach ($quote->items as $item) {
                $copy->items()->create($item->only(['product_id', 'product_variant_id', 'description', 'quantity', 'unit_price', 'discount', 'tax']));
            }

            return $copy;
        });

        $this->notifyApproversIfPending($copy);

        return response()->json([
            'success' => true,
            'message' => 'تم نسخ عرض السعر',
            'data' => $this->loadFull($copy),
        ], 201);
    }

    public function convertToSalesOrder(Quote $quote)
    {
        $this->authorizeQuote($quote);

        // A conversion that half-succeeded would leave an order carrying the
        // quote's totals with only some of its lines. The quote row is locked
        // so a double click cannot make two orders out of one acceptance.
        $result = DB::transaction(function () use ($quote) {
            $quote = Quote::whereKey($quote->id)->lockForUpdate()->first();

            if ($quote->status !== Quote::STATUS_ACCEPTED) {
                return ['error' => 'يمكن تحويل عروض الأسعار المقبولة فقط إلى طلبات بيع', 'code' => 400];
            }

            $existing = $quote->salesOrder()->first();
            if ($existing) {
                return [
                    'error' => "تحوّل عرض السعر مسبقاً إلى طلب البيع {$existing->order_number}",
                    'code' => 409,
                    'order' => $existing,
                ];
            }

            $salesOrder = SalesOrder::create([
                'order_number' => DocumentNumbers::format('sales_order', ((int) SalesOrder::max('id')) + 1),
                'customer_id' => $quote->customer_id,
                'quote_id' => $quote->id,
                'status' => SalesOrder::STATUS_PENDING,
                'order_date' => now(),
                'subtotal' => $quote->subtotal,
                'tax' => $quote->tax,
                'discount' => $quote->discount,
                'discount_percent' => ($quote->discount > 0 && $quote->subtotal > 0) ? round(($quote->discount / $quote->subtotal) * 100, 2) : 0,
                'total' => $quote->total,
                'notes' => $quote->notes,
                'created_by' => auth()->id(),
                // As with an order entered by hand: owned by whoever made it,
                // so it shows up in someone's orders and has someone to chase it.
                'assigned_employee_id' => Employee::where('user_id', auth()->id())->value('id'),
            ]);

            foreach ($quote->items()->with('product.variants', 'variant')->get() as $item) {
                // Quotes saved before lines kept their variant still name the
                // size in the description; read it back where it is unambiguous.
                $variant = $item->variant
                    ?: ($item->product ? app(SalesOrderWorkflowService::class)->variantNamedBy($item->product, $item->description) : null);

                $salesOrder->items()->create([
                    'product_id' => $item->product_id,
                    'product_variant_id' => $variant?->id,
                    'description' => $item->description ?: $item->product?->name_ar,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount' => $item->discount,
                    'tax' => $item->tax,
                ]);
            }

            SalesOrderStatusHistory::create([
                'sales_order_id' => $salesOrder->id,
                'from_status' => null,
                'to_status' => SalesOrder::STATUS_PENDING,
                'note' => "من عرض السعر {$quote->quote_number}",
                'user_id' => auth()->id(),
            ]);

            return ['order' => $salesOrder];
        });

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'message' => $result['error'],
                'data' => isset($result['order'])
                    ? $result['order']->only(['id', 'order_number', 'status'])
                    : null,
            ], $result['code']);
        }

        $salesOrder = $result['order']->load(['customer', 'creator', 'items.product']);

        return response()->json([
            'success' => true,
            'message' => 'تم تحويل عرض السعر إلى طلب بيع بنجاح',
            'data' => $salesOrder,
        ], 201);
    }

    /**
     * The reverse of convertToSalesOrder(): a draft quote copied from a sales
     * order, linked back through the order's quote_id. An order that already
     * has a quote returns it (409) instead of making a second one.
     */
    public function createFromSalesOrder(SalesOrder $salesOrder)
    {
        $user = auth()->user();
        if ($user?->isSalesScoped()) {
            $employeeId = $user->employee?->id;
            $own = $salesOrder->created_by === $user->id
                || ($employeeId && (int) $salesOrder->assigned_employee_id === (int) $employeeId);
            if (! $own) {
                return $this->refuse('هذا الطلب غير مسند إليك', 403);
            }
        }
        $this->ensureOwnCustomer((int) $salesOrder->customer_id);

        $result = DB::transaction(function () use ($salesOrder) {
            $order = SalesOrder::whereKey($salesOrder->id)->lockForUpdate()->first();

            if ($order->status === SalesOrder::STATUS_CANCELLED) {
                return ['error' => 'لا يمكن إنشاء عرض سعر من طلب بيع ملغي', 'code' => 400];
            }
            if ($order->quote_id && ($existing = Quote::find($order->quote_id))) {
                return ['error' => "للطلب عرض سعر مرتبط مسبقاً {$existing->quote_number}", 'code' => 409, 'quote' => $existing];
            }

            $quote = Quote::create([
                'quote_number' => Quote::nextNumber(),
                'customer_id' => $order->customer_id,
                'status' => Quote::STATUS_DRAFT,
                'subtotal' => $order->subtotal,
                'tax' => $order->tax,
                'discount' => $order->discount,
                'total' => $order->total,
                'notes' => $order->notes,
                'created_by' => auth()->id(),
            ]);

            foreach ($order->items()->get() as $item) {
                $quote->items()->create([
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount' => $item->discount,
                    'tax' => $item->tax,
                    'total' => $item->total,
                ]);
            }

            $order->forceFill(['quote_id' => $quote->id])->save();

            return ['quote' => $quote];
        });

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'message' => $result['error'],
                'data' => isset($result['quote']) ? $result['quote']->only(['id', 'quote_number', 'status']) : null,
            ], $result['code']);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء عرض سعر (مسودة) من طلب البيع',
            'data' => $this->loadFull($result['quote']),
        ], 201);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** A manager approves the quote, so the rep may send it to the customer. */
    public function approve(Request $request, Quote $quote)
    {
        return $this->decideApproval($request, $quote, Quote::APPROVAL_APPROVED);
    }

    /** A manager sends the quote back to the rep, with the reason. */
    public function rejectApproval(Request $request, Quote $quote)
    {
        return $this->decideApproval($request, $quote, Quote::APPROVAL_REJECTED);
    }

    private function decideApproval(Request $request, Quote $quote, string $decision)
    {
        $this->authorizeQuote($quote);

        $validated = $request->validate([
            'note' => ($decision === Quote::APPROVAL_REJECTED ? 'required' : 'nullable').'|string|max:1000',
        ]);

        if ($quote->salesOrder()->exists() || ! in_array($quote->status, Quote::EDITABLE_STATUSES, true)) {
            return $this->refuse('لا يمكن تغيير اعتماد عرض سعر أُغلق أو تحوّل إلى طلب بيع.', 422);
        }

        $quote->update([
            'approval_status' => $decision,
            'approved_by' => auth()->id(),
            'approved_at' => now(),
            'approval_note' => $validated['note'] ?? null,
        ]);

        if ($quote->created_by && (int) $quote->created_by !== (int) auth()->id()) {
            $approved = $decision === Quote::APPROVAL_APPROVED;
            $this->notify(
                [$quote->created_by],
                $approved ? "تم اعتماد عرض السعر {$quote->quote_number}" : "رُفض اعتماد عرض السعر {$quote->quote_number}",
                $approved
                    ? 'يمكنك الآن إرسال العرض للعميل.'
                    : 'السبب: '.($validated['note'] ?? ''),
                $quote,
            );
        }

        return response()->json([
            'success' => true,
            'message' => $decision === Quote::APPROVAL_APPROVED ? 'تم اعتماد عرض السعر' : 'تم رفض اعتماد عرض السعر',
            'data' => $this->loadFull($quote),
        ]);
    }

    private function canApprove(): bool
    {
        return (bool) auth()->user()?->hasPermission('quotes.approve');
    }

    /**
     * Approval fields for a quote being written: an approver's own quote is
     * approved as written; anyone else's waits for a manager.
     */
    private function approvalOnSave(): array
    {
        if ($this->canApprove()) {
            return [
                'approval_status' => Quote::APPROVAL_APPROVED,
                'approved_by' => auth()->id(),
                'approved_at' => now(),
                'approval_note' => null,
            ];
        }

        return [
            'approval_status' => Quote::APPROVAL_PENDING,
            'approved_by' => null,
            'approved_at' => null,
            'approval_note' => null,
        ];
    }

    private function notifyApproversIfPending(Quote $quote): void
    {
        if ($quote->approval_status !== Quote::APPROVAL_PENDING) {
            return;
        }

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'quotes.approve')
            ->pluck('role_has_permissions.role_id');

        $userIds = User::whereHas('roles', fn ($q) => $q->whereIn('roles.id', $roleIds))
            ->pluck('id')
            ->merge(app(NotificationService::class)->adminIds())
            ->unique()
            ->reject(fn ($id) => (int) $id === (int) auth()->id())
            ->values()
            ->all();

        $customer = $quote->customer()->value('name');
        $this->notify(
            $userIds,
            "عرض سعر بانتظار الاعتماد {$quote->quote_number}",
            trim(($customer ? "العميل: {$customer} — " : '').'الإجمالي: '.number_format((float) $quote->total, 2)),
            $quote,
        );
    }

    /** Best effort: a notification failure must never undo the quote. */
    private function notify(array $userIds, string $title, string $message, Quote $quote): void
    {
        if ($userIds === []) {
            return;
        }

        try {
            app(NotificationService::class)->sendToUsers($userIds, $title, $message, 'quote', [
                'quote_id' => $quote->id,
                'quote_number' => $quote->quote_number,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function validateQuote(Request $request): array
    {
        return $request->validate([
            'customer_id' => 'required|exists:customers,id',
            // Today counts: a quote good for the day it is written is a real offer.
            'valid_until' => 'nullable|date|after_or_equal:today',
            'discount' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'terms' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.tax' => 'nullable|numeric|min:0',
        ]);
    }

    /**
     * The lines as they will be stored. A discount larger than the line would
     * make the customer owe less than nothing for it, so that is refused here
     * rather than surfacing later as a negative total.
     */
    private function buildLines(array $items): array
    {
        $names = Product::whereIn('id', collect($items)->pluck('product_id'))->pluck('name_ar', 'id');
        $errors = [];

        $lines = collect($items)->values()->map(function (array $item, int $i) use ($names, &$errors) {
            $gross = (float) $item['unit_price'] * (int) $item['quantity'];
            $discount = (float) ($item['discount'] ?? 0);

            if ($discount > $gross + 0.00001) {
                $errors["items.{$i}.discount"] = 'خصم السطر أكبر من قيمته.';
            }

            $variantId = ! empty($item['product_variant_id']) ? (int) $item['product_variant_id'] : null;
            if ($variantId && ! ProductVariant::whereKey($variantId)->where('product_id', $item['product_id'])->exists()) {
                $errors["items.{$i}.product_variant_id"] = 'المتغير لا يتبع هذا المنتج.';
            }

            return [
                'product_id' => $item['product_id'],
                'product_variant_id' => $variantId,
                'description' => ($item['description'] ?? null) ?: ($names[$item['product_id']] ?? null),
                'quantity' => (int) $item['quantity'],
                'unit_price' => (float) $item['unit_price'],
                'discount' => $discount,
                'tax' => (float) ($item['tax'] ?? 0),
            ];
        })->all();

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    private function totals(array $lines, array $validated): array
    {
        $subtotal = collect($lines)->sum(
            fn (array $line) => ($line['unit_price'] * $line['quantity']) - $line['discount'] + $line['tax']
        );
        $discount = (float) ($validated['discount'] ?? 0);
        $tax = (float) ($validated['tax'] ?? 0);

        if ($discount > $subtotal + 0.00001) {
            throw ValidationException::withMessages(['discount' => 'الخصم أكبر من قيمة البنود.']);
        }

        return [
            'subtotal' => round($subtotal, 5),
            'discount' => $discount,
            'tax' => $tax,
            'total' => round($subtotal - $discount + $tax, 5),
        ];
    }

    private function applyScope($query, Request $request): void
    {
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('search')) {
            $query->whereSearch([
                'quote_number', 'notes', 'customer.name', 'customer.phone', 'customer.company',
            ], $request->search);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
    }

    /**
     * Counts and values per status, and the two figures that call for action:
     * open quotes that have lapsed, and those running out this week.
     */
    private function summary($query): array
    {
        $rows = (clone $query)->reorder()->setEagerLoads([])
            ->getQuery()
            ->select('status', DB::raw('COUNT(*) as count'), DB::raw('COALESCE(SUM(total), 0) as value'))
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $byStatus = [];
        foreach (array_keys(Quote::TRANSITIONS) as $status) {
            $byStatus[$status] = [
                'count' => (int) ($rows[$status]->count ?? 0),
                'value' => round((float) ($rows[$status]->value ?? 0), 2),
            ];
        }

        $open = fn () => (clone $query)->reorder()->setEagerLoads([])->whereIn('status', Quote::EDITABLE_STATUSES);

        $converted = (clone $query)->reorder()->setEagerLoads([])->has('salesOrder')->count();
        $decided = $byStatus['accepted']['count'] + $byStatus['rejected']['count'] + $byStatus['expired']['count'];

        return [
            'total' => array_sum(array_column($byStatus, 'count')),
            'by_status' => $byStatus,
            'open_value' => round($byStatus['draft']['value'] + $byStatus['sent']['value'], 2),
            'lapsed' => $open()->whereDate('valid_until', '<', today())->count(),
            'expiring' => $open()->whereDate('valid_until', '>=', today())
                ->whereDate('valid_until', '<=', today()->addDays(7))->count(),
            'converted' => $converted,
            'awaiting_conversion' => max(0, $byStatus['accepted']['count'] - $converted),
            // Of the quotes the customer has answered, how many they took.
            'win_rate' => $decided ? round($byStatus['accepted']['count'] / $decided * 100, 1) : null,
        ];
    }

    private function present(Quote $quote): array
    {
        return $quote->toArray() + [
            'currency' => base_currency_code(),
            'is_past_validity' => $quote->isPastValidity(),
            'allowed_statuses' => $quote->salesOrder ? [] : (Quote::TRANSITIONS[$quote->status] ?? []),
            'is_editable' => ! $quote->salesOrder && in_array($quote->status, Quote::EDITABLE_STATUSES, true),
            // Sending or sharing the quote with the customer waits for approval.
            'can_share' => $quote->isApproved(),
            'can_approve' => $this->canApprove() && ! $quote->salesOrder
                && in_array($quote->status, Quote::EDITABLE_STATUSES, true),
        ];
    }

    private function loadFull(Quote $quote): array
    {
        // The printed quote shows the customer's full contact card and product images.
        $quote->refresh()->load([
            'customer:id,name,phone,company,email,address,tax_number',
            'creator:id,name',
            'approver:id,name',
            'salesOrder:id,quote_id,order_number,status',
            'items.product:id,name_ar,name_en,sku,unit,price,image_main',
            'items.variant:id,product_id,sku,size,color,material,specs',
        ]);
        $quote->loadCount('items');

        return $this->present($quote);
    }

    /** A sales rep reaches only their own quotes and their customers' (Quote::scopeVisibleTo). */
    private function authorizeQuote(Quote $quote): void
    {
        if (! $quote->isVisibleTo(auth()->user())) {
            abort(403, 'غير مصرح لك بالوصول إلى عرض السعر هذا.');
        }
    }

    /**
     * A sales rep writes new quotes for their own customers only
     * (Customer::scopeServedBy). Admins and managers quote anyone.
     */
    private function ensureOwnCustomer(int $customerId): void
    {
        $user = auth()->user();
        if (! $user?->isSalesScoped()) {
            return;
        }

        $employeeId = $user->employee?->id;
        if (! $employeeId || ! Customer::whereKey($customerId)->servedBy($employeeId)->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => 'هذا العميل غير مسند إليك. يمكنك إنشاء عروض أسعار لعملائك فقط.',
            ]);
        }
    }

    private function refuse(string $message, int $code)
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null], $code);
    }
}
