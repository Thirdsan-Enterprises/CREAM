<?php

namespace App\Http\Controllers;

use App\Models\EditLog;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\User;
use App\Services\CustomerStanding;
use App\Services\LedgerService;
use App\Services\SaleLines;
use App\Support\StoreScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bar tabs: a table or customer runs a tab through the evening. Each round
 * is taken off stock when it is served (the bottle is gone either way);
 * the money is a sale only when the tab is closed and paid, so a branch's
 * takings show what was actually collected.
 */
class TabController extends Controller
{
    /** How long a cashier may still take a line they added off a tab. */
    public const CASHIER_VOID_MINUTES = 15;

    public function __construct(
        private readonly SaleLines $lines,
        private readonly LedgerService $ledgerService,
    ) {}

    /** Open tabs at the branch (?status=closed: closed today). */
    public function index(Request $request)
    {
        $storeId = StoreScope::resolveRequired($request->user(), $request->integer('store_id') ?: null);
        $query = Tab::query()->where('store_id', $storeId)->with(['items.item:id,name', 'openedBy:id,name']);
        if ($request->input('status') === 'closed') {
            $query->whereNotNull('closed_at')->where('closed_at', '>=', \App\Services\StockService::startOfToday())->latest('closed_at');
        } else {
            $query->whereNull('closed_at')->whereNull('cancelled_at')->orderBy('opened_at');
        }

        return response()->json(['data' => $query->get()->map(fn (Tab $t) => $this->row($t))->values()]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'store_id' => ['nullable', 'exists:stores,id'],
        ], ['label.required' => 'Name the tab: a table number or the customer.']);
        $storeId = StoreScope::resolveRequired($user, $data['store_id'] ?? null);
        StoreScope::assertAccess($user, $storeId);
        $store = Store::findOrFail($storeId);
        if (! $store->sells) {
            throw ValidationException::withMessages(['store_id' => ["{$store->name} does not sell. Choose a branch."]]);
        }
        $label = trim($data['label']);
        if (Tab::where('store_id', $storeId)->whereNull('closed_at')->whereNull('cancelled_at')->where('label', $label)->exists()) {
            throw ValidationException::withMessages(['label' => ["\"{$label}\" already has an open tab. Add to it, or use another name."]]);
        }

        $tab = Tab::create(['store_id' => $storeId, 'label' => $label, 'opened_by' => $user->id, 'opened_at' => now()]);

        return response()->json($this->row($tab->load(['items', 'openedBy:id,name'])), 201);
    }

    /** A round: on the menu, in stock, priced now and taken off the shelf. */
    public function addItems(Request $request, Tab $tab)
    {
        $user = $request->user();
        $this->assertOpen($user, $tab);
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_type' => ['required', Rule::in([SaleItem::TYPE_PLATE, SaleItem::TYPE_DRINK, SaleItem::TYPE_ITEM])],
            'lines.*.item_id' => ['nullable', 'required_unless:lines.*.item_type,'.SaleItem::TYPE_PLATE, 'exists:items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0'],
        ]);
        $lines = SaleLines::nonEmpty($data['lines']);

        DB::transaction(function () use ($lines, $tab, $user) {
            $this->lines->assertInStock($lines, $tab->store_id);
            [$priced] = $this->lines->price($lines, $tab->store_id);
            foreach ($priced as $line) {
                $item = $tab->items()->create([...$line, 'added_by' => $user->id]);
                $this->lines->consume([$line], $tab->store_id, $user->id, $item->stockNote());
            }
        });

        return response()->json($this->row($tab->fresh(['items.item:id,name', 'openedBy:id,name'])));
    }

    /** Take a line off (served by mistake, sent back): it goes back on the shelf. */
    public function voidItem(Request $request, Tab $tab, TabItem $item)
    {
        $user = $request->user();
        $this->assertOpen($user, $tab);
        abort_unless($item->tab_id === $tab->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Say why this is coming off the tab.',
        ]);
        if ($item->voided_at) {
            throw ValidationException::withMessages(['item' => ['That line is already off the tab.']]);
        }
        $mayVoid = $user->isAdmin() || $user->role === User::ROLE_STORE_MANAGER
            || ($item->added_by === $user->id && $item->created_at->gt(now()->subMinutes(self::CASHIER_VOID_MINUTES)));
        if (! $mayVoid) {
            abort(403, 'Ask the manager to take this off: it was added more than '.self::CASHIER_VOID_MINUTES.' minutes ago or by someone else.');
        }

        DB::transaction(function () use ($item, $tab, $user, $data) {
            $this->returnStock($item, $tab->store_id, $user->id, "Tab {$tab->label}: taken off: ".trim($data['reason']));
            $item->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => trim($data['reason'])]);
            EditLog::record($user, 'tab', $tab->id, "Tab {$tab->label}", 'line_voided',
                ['line' => ['from' => (float) $item->qty.' x '.($item->item?->name ?? 'Plate'), 'to' => null]],
                $data['reason'], $tab->store_id);
        });

        return response()->json($this->row($tab->fresh(['items.item:id,name', 'openedBy:id,name'])));
    }

    /** Paid: the tab becomes one sale, paid the way the customer chooses. */
    public function close(Request $request, Tab $tab)
    {
        $user = $request->user();
        $this->assertOpen($user, $tab);
        $data = $request->validate([
            'payment_method' => ['required', Rule::in([
                Sale::PAYMENT_CASH, Sale::PAYMENT_MOMO, Sale::PAYMENT_AIRTEL, Sale::PAYMENT_ACCOUNT, Sale::PAYMENT_LPO, Sale::PAYMENT_ROOM,
            ])],
            'customer_id' => ['nullable', 'exists:customers,id', 'required_if:payment_method,'.Sale::PAYMENT_ACCOUNT.','.Sale::PAYMENT_LPO],
            'booking_id' => ['nullable', 'required_if:payment_method,'.Sale::PAYMENT_ROOM, 'exists:bookings,id'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'discount_note' => ['nullable', 'string', 'max:255'],
        ]);
        $discount = round((float) ($data['discount'] ?? 0), 2);
        if ($discount > 0 && trim((string) ($data['discount_note'] ?? '')) === '') {
            throw ValidationException::withMessages(['discount_note' => ['Say why there is a discount.']]);
        }
        $items = $tab->items()->whereNull('voided_at')->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['tab' => ['Nothing is on this tab. Cancel it instead.']]);
        }
        [$customer, $lpo, $method] = $this->lines->payer($data['payment_method'], $data['customer_id'] ?? null, $tab->store_id);
        $booking = $this->lines->roomBooking($method, $data['booking_id'] ?? null, $tab->store_id);
        $priced = $items->map(fn (TabItem $i) => $i->only(['item_type', 'item_id', 'qty', 'unit_price', 'line_total']))->all();
        $total = (float) $items->sum('line_total');

        $sale = DB::transaction(function () use ($tab, $items, $priced, $total, $discount, $data, $customer, $lpo, $method, $user, $booking) {
            if ($lpo) {
                $this->lines->assertLpoCovers($lpo, $priced);
            }
            if ($discount >= $total) {
                throw ValidationException::withMessages(['discount' => ['The discount must be less than the tab ('.number_format($total).').']]);
            }
            $sale = Sale::create([
                'store_id' => $tab->store_id,
                'sold_by' => $user->id,
                'payment_method' => $method,
                'customer_id' => $customer?->id,
                'customer_lpo_id' => $lpo?->id,
                'booking_id' => $booking?->id,
                'total' => $total - $discount,
                'discount' => $discount,
                'discount_note' => $discount > 0 ? trim($data['discount_note']) : null,
                'sold_at' => now(),
            ]);
            foreach ($priced as $line) {
                $sale->items()->create($line);
            }
            // The stock already left with each round: it now belongs to the
            // sale, so voiding the sale later puts it back.
            StockMovement::whereIn('note', $items->map->stockNote()->all())
                ->where('type', StockMovement::TYPE_CONSUMPTION)
                ->update(['note' => 'Sale #'.$sale->id]);
            if ($customer) {
                $this->ledgerService->debit($customer, $total - $discount, $sale->id, $user->id,
                    "Sale #{$sale->id} (tab {$tab->label})".($lpo ? ' on LPO '.($lpo->number ?: '#'.$lpo->id) : ''));
            }
            if ($booking) {
                $this->lines->chargeRoom($booking, $sale, $user->id, "Bar tab {$tab->label}");
            }
            $tab->update(['closed_at' => now(), 'sale_id' => $sale->id]);

            return $sale;
        });

        $body = $sale->load('items.item')->toArray();
        if ($customer) {
            $body['customer_account'] = app(CustomerStanding::class)->for($customer->fresh());
        }

        return response()->json($body, 201);
    }

    /** Opened by mistake, or walked out on: every line goes back, logged. */
    public function cancel(Request $request, Tab $tab)
    {
        $user = $request->user();
        $this->assertOpen($user, $tab);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Say why this tab is cancelled.',
        ]);
        $live = $tab->items()->whereNull('voided_at')->get();
        if ($live->isNotEmpty() && ! ($user->isAdmin() || $user->role === User::ROLE_STORE_MANAGER)) {
            abort(403, 'Only the manager can cancel a tab with drinks on it.');
        }

        DB::transaction(function () use ($tab, $live, $user, $data) {
            foreach ($live as $item) {
                $this->returnStock($item, $tab->store_id, $user->id, "Tab {$tab->label} cancelled: ".trim($data['reason']));
                $item->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => trim($data['reason'])]);
            }
            $tab->update(['cancelled_at' => now(), 'cancel_reason' => trim($data['reason'])]);
            EditLog::record($user, 'tab', $tab->id, "Tab {$tab->label}", 'cancelled',
                ['total' => ['from' => (float) $live->sum('line_total'), 'to' => 0]], $data['reason'], $tab->store_id);
        });

        return response()->json(['cancelled' => true]);
    }

    private function assertOpen(User $user, Tab $tab): void
    {
        StoreScope::assertAccess($user, $tab->store_id);
        if (! $tab->isOpen()) {
            throw ValidationException::withMessages(['tab' => ["The tab \"{$tab->label}\" is already ".($tab->closed_at ? 'paid' : 'cancelled').'.']]);
        }
    }

    private function returnStock(TabItem $item, int $storeId, int $userId, string $note): void
    {
        $taken = StockMovement::where('note', $item->stockNote())->where('type', StockMovement::TYPE_CONSUMPTION)->get();
        foreach ($taken as $movement) {
            StockMovement::create([
                'item_id' => $movement->item_id,
                'store_id' => $storeId,
                'type' => StockMovement::TYPE_ADJUSTMENT,
                'qty' => abs((float) $movement->qty),
                'note' => $note,
                'user_id' => $userId,
                'occurred_at' => now(),
            ]);
        }
    }

    private function row(Tab $tab): array
    {
        $items = $tab->items->sortBy('id')->values();

        return [
            'id' => $tab->id,
            'store_id' => $tab->store_id,
            'label' => $tab->label,
            'opened_at' => $tab->opened_at,
            'opened_by' => $tab->openedBy?->name,
            'closed_at' => $tab->closed_at,
            'sale_id' => $tab->sale_id,
            'total' => (float) $items->whereNull('voided_at')->sum('line_total'),
            'items' => $items->map(fn (TabItem $i) => [
                'id' => $i->id,
                'item_id' => $i->item_id,
                'name' => $i->item?->name ?? 'Plate',
                'qty' => (float) $i->qty,
                'unit_price' => (float) $i->unit_price,
                'line_total' => (float) $i->line_total,
                'added_at' => $i->created_at,
                'added_by' => $i->added_by,
                'voided' => $i->voided_at !== null,
                'void_reason' => $i->void_reason,
            ])->all(),
        ];
    }
}
