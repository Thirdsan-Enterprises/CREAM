<?php

namespace App\Http\Controllers;

use App\Models\EditLog;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Store;
use App\Services\StockService;
use App\Support\StoreScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockMovementController extends Controller
{
    public function __construct(private readonly StockService $stockService) {}

    public function status(Request $request)
    {
        $user = $request->user();
        // Procurement looks at any branch's stock to decide what to send.
        if ($user->isProcurement() && $request->filled('store_id')) {
            $storeId = $request->integer('store_id');
        } else {
            $storeId = StoreScope::resolveRequired($user, $request->integer('store_id') ?: null);
            StoreScope::assertAccess($user, $storeId);
        }

        return response()->json([
            'store_id' => $storeId,
            'items' => $this->stockService->storeItemStatuses($storeId),
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();

        $query = StockMovement::query()->with(['item', 'store', 'user'])->orderByDesc('occurred_at');

        $storeId = StoreScope::resolve($user, $request->integer('store_id') ?: null);
        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        if ($request->filled('item_id')) {
            $query->where('item_id', $request->integer('item_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('from')) {
            $query->where('occurred_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->where('occurred_at', '<=', $request->date('to')->endOfDay());
        }

        return $query->paginate($this->perPage($request));
    }

    public function purchase(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'store_id' => ['nullable', 'exists:stores,id'],
            'item_id' => ['required', 'exists:items,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            // What was paid, for the procurement ledger: per unit, or the
            // total for the whole quantity.
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'total_cost' => ['nullable', 'numeric', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $unitCost = $data['unit_cost'] ?? (isset($data['total_cost']) ? round($data['total_cost'] / $data['qty'], 2) : null);

        $storeId = StoreScope::resolveRequired($user, $data['store_id'] ?? null);
        StoreScope::assertAccess($user, $storeId);

        $item = Item::findOrFail($data['item_id']);
        $store = Store::findOrFail($storeId);
        if (! Store::stockPerBranch() && ! $store->is_main && ! $item->is_drink) {
            throw ValidationException::withMessages([
                'store_id' => ['Purchases (Stock In) can only be recorded at the main store.'],
            ]);
        }

        $movement = StockMovement::create([
            'item_id' => $data['item_id'],
            'store_id' => $storeId,
            'type' => StockMovement::TYPE_PURCHASE,
            'qty' => $data['qty'],
            'unit_cost' => $unitCost,
            'supplier' => isset($data['supplier']) ? trim($data['supplier']) : null,
            'note' => $data['note'] ?? null,
            'user_id' => $user->id,
            'occurred_at' => $data['occurred_at'] ?? now(),
        ]);

        return response()->json($movement, 201);
    }

    public function consumption(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'store_id' => ['nullable', 'exists:stores,id'],
            'item_id' => ['required', 'exists:items,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'note' => ['nullable', 'string'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $storeId = StoreScope::resolveRequired($user, $data['store_id'] ?? null);
        StoreScope::assertAccess($user, $storeId);

        $movement = StockMovement::create([
            'item_id' => $data['item_id'],
            'store_id' => $storeId,
            'type' => StockMovement::TYPE_CONSUMPTION,
            'qty' => -abs($data['qty']),
            'note' => $data['note'] ?? null,
            'user_id' => $user->id,
            'occurred_at' => $data['occurred_at'] ?? now(),
        ]);

        return response()->json($movement, 201);
    }

    public function adjustment(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'store_id' => ['nullable', 'exists:stores,id'],
            'item_id' => ['required', 'exists:items,id'],
            'qty' => ['required', 'numeric', 'not_in:0'],
            'note' => ['required', 'string'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $storeId = StoreScope::resolveRequired($user, $data['store_id'] ?? null);
        StoreScope::assertAccess($user, $storeId);

        $movement = DB::transaction(function () use ($data, $storeId, $user) {
            $before = $this->stockService->balance((int) $data['item_id'], $storeId);
            $movement = StockMovement::create([
                'item_id' => $data['item_id'],
                'store_id' => $storeId,
                'type' => StockMovement::TYPE_ADJUSTMENT,
                'qty' => $data['qty'],
                'note' => $data['note'],
                'user_id' => $user->id,
                'occurred_at' => $data['occurred_at'] ?? now(),
            ]);

            // A correction changes a balance people already counted on, so
            // it goes in the change log too.
            $item = Item::find($data['item_id']);
            EditLog::record(
                $user, 'stock', $item->id, $item->name.' at '.Store::find($storeId)->name, 'stock_corrected',
                ['balance' => ['from' => $before, 'to' => $before + (float) $data['qty']]],
                $data['note'], $storeId,
            );

            return $movement;
        });

        return response()->json($movement, 201);
    }
}
