<?php

namespace App\Services;

use App\Http\Controllers\SaleController;
use App\Models\Customer;
use App\Models\CustomerLpo;
use App\Models\Item;
use App\Models\ItemStoreSetting;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\Store;
use Illuminate\Validation\ValidationException;

/**
 * What a sale and a bar tab share: checking the lines are on the menu and
 * in stock, pricing them, taking them off stock, and who pays.
 *
 * A "portion" item (a shot) is sold from another item's stock (the bottle):
 * selling one takes 1/portions_per_unit of a bottle off the shelf.
 */
class SaleLines
{
    public function __construct(
        private readonly PricingService $pricingService,
        private readonly StockService $stockService,
    ) {}

    /** Drops empty lines; refuses a sale with nothing on it. */
    public static function nonEmpty(array $lines): array
    {
        $lines = array_values(array_filter($lines, fn ($line) => (float) $line['qty'] > 0));
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => ['Add at least one plate or item to the sale.']]);
        }

        return $lines;
    }

    /**
     * The stock each line takes, in the stock item's own unit: a bottle for
     * a shot, the drink itself otherwise. [stock item id => qty]
     */
    public function stockNeeds(array $lines): array
    {
        $needs = [];
        $ids = array_filter(array_column($lines, 'item_id'));
        $items = Item::whereIn('id', $ids)->get()->keyBy('id');
        foreach ($lines as $line) {
            $item = ($line['item_id'] ?? null) ? ($items[$line['item_id']] ?? null) : null;
            if ($item === null || ($line['item_type'] ?? null) === SaleItem::TYPE_PLATE && ! $item->daily_stock) {
                continue;
            }
            if ($item->portion_of_item_id && $item->portions_per_unit) {
                $needs[$item->portion_of_item_id] = ($needs[$item->portion_of_item_id] ?? 0)
                    + (float) $line['qty'] / $item->portions_per_unit;
            } elseif ($item->tracks_stock) {
                $needs[$item->id] = ($needs[$item->id] ?? 0) + (float) $line['qty'];
            }
        }

        return array_map(fn ($q) => round($q, 4), $needs);
    }

    /**
     * Every line is on this branch's menu and there is enough on the shelf
     * (lines for the same drink, or shots from the same bottle, add up).
     */
    public function assertInStock(array $lines, int $storeId): void
    {
        $ids = [];
        foreach ($lines as $line) {
            if (($line['item_type'] ?? null) !== SaleItem::TYPE_PLATE || ! empty($line['item_id'])) {
                $ids[] = $line['item_id'] ?? null;
            }
        }
        $items = Item::whereIn('id', array_filter($ids))->get();
        $branch = Store::find($storeId)?->name;
        // Kitchen stock (rice, oil) is not sold over the counter: say so
        // before talking about how much of it is left.
        foreach ($items as $item) {
            if (! $item->is_sellable && ! $item->is_drink) {
                throw ValidationException::withMessages(['lines' => ["{$item->name} is not on the menu."]]);
            }
            $offMenu = ItemStoreSetting::where('item_id', $item->id)->where('store_id', $storeId)
                ->where('on_menu', false)->exists();
            if ($offMenu) {
                throw ValidationException::withMessages(['lines' => ["{$item->name} is not on the menu at {$branch}."]]);
            }
        }

        $sold = $items->keyBy('id');
        foreach ($this->stockNeeds($lines) as $stockItemId => $qty) {
            // Serialise sales of the same drink at the same branch, so two
            // cashiers cannot both sell the last bottle.
            ItemStoreSetting::query()
                ->where('item_id', $stockItemId)->where('store_id', $storeId)
                ->lockForUpdate()->first();

            $available = $this->stockService->balance($stockItemId, $storeId);
            if ($qty <= $available + 0.00005) {
                continue;
            }
            $item = Item::find($stockItemId);
            $left = max($available, 0);
            $shot = $sold->first(fn (Item $i) => $i->portion_of_item_id === $stockItemId);
            $message = match (true) {
                $shot !== null => 'Only '.floor($left * $shot->portions_per_unit + 0.0001)." {$shot->name} left at {$branch} "
                    .'('.rtrim(rtrim(number_format($left, 2), '0'), '.')." {$item->unit} of {$item->name}). Record the purchase first.",
                (bool) $item?->daily_stock => $left <= 0
                    ? "No {$item->name} plates left today at {$branch}. Add today's plates first."
                    : "Only {$left} {$item->name} plates left today at {$branch}: cannot sell {$qty}.",
                default => "Only {$left} {$item?->name} in stock at {$branch}: cannot sell {$qty}. Record the purchase first.",
            };
            throw ValidationException::withMessages(['lines' => [$message]]);
        }
    }

    /**
     * Prices each line at today's branch price.
     *
     * @return array{0: list<array<string, mixed>>, 1: float}
     */
    public function price(array $lines, int $storeId): array
    {
        $priced = [];
        $total = 0.0;
        foreach ($lines as $line) {
            $item = null;
            if ($line['item_type'] === SaleItem::TYPE_PLATE && empty($line['item_id'])) {
                $unitPrice = $this->pricingService->currentPlatePrice($storeId);
            } else {
                $item = Item::findOrFail($line['item_id']);
                $unitPrice = $this->pricingService->currentItemPrice($item->id, $storeId);
                if ($unitPrice === null) {
                    throw ValidationException::withMessages(['lines' => ["No price is set for {$item->name}."]]);
                }
            }
            $lineTotal = round($unitPrice * $line['qty'], 2);
            $total += $lineTotal;
            $priced[] = [
                // A lunch (Beef, Fish...) is a plate: it counts in plates
                // sold and plate revenue, and names the dish.
                'item_type' => $item === null || SaleController::isLunch($item)
                    ? SaleItem::TYPE_PLATE
                    : ($item->is_drink ? SaleItem::TYPE_DRINK : SaleItem::TYPE_ITEM),
                'item_id' => $item?->id,
                'qty' => $line['qty'],
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return [$priced, $total];
    }

    /** Takes the lines off the branch's shelf, labelled with [note]. */
    public function consume(array $lines, int $storeId, int $userId, string $note): void
    {
        foreach ($this->stockNeeds($lines) as $stockItemId => $qty) {
            StockMovement::create([
                'item_id' => $stockItemId,
                'store_id' => $storeId,
                'type' => StockMovement::TYPE_CONSUMPTION,
                'qty' => -abs($qty),
                'note' => $note,
                'user_id' => $userId,
                'occurred_at' => now(),
            ]);
        }
    }

    /**
     * Who pays for an account or LPO sale, and the method it is recorded
     * under: an LPO customer is always charged by LPO.
     *
     * @return array{0: ?Customer, 1: ?CustomerLpo, 2: string}
     */
    public function payer(string $method, ?int $customerId, int $storeId): array
    {
        if (! in_array($method, [Sale::PAYMENT_ACCOUNT, Sale::PAYMENT_LPO], true)) {
            return [null, null, $method];
        }
        $customer = Customer::findOrFail($customerId);
        if ($customer->store_id !== null && $customer->store_id !== $storeId) {
            $home = $customer->store?->name ?? 'another branch';
            throw ValidationException::withMessages([
                'customer_id' => ["{$customer->name} is a customer of {$home}. Charge their account at {$home}, or ask the owner to move it."],
            ]);
        }
        if (! $customer->is_active) {
            throw ValidationException::withMessages(['customer_id' => ["{$customer->name}'s account is closed."]]);
        }
        if ($customer->account_type === Customer::TYPE_LPO) {
            $lpo = $customer->currentLpo() ?? throw ValidationException::withMessages([
                'customer_id' => ["{$customer->name} has no LPO yet. Record the LPO on their account first."],
            ]);

            return [$customer, $lpo, Sale::PAYMENT_LPO];
        }
        if ($method === Sale::PAYMENT_LPO) {
            throw ValidationException::withMessages([
                'customer_id' => ["{$customer->name} is not an LPO account. Choose Account to charge them."],
            ]);
        }

        return [$customer, null, $method];
    }

    /**
     * A meal or drinks put on a hotel guest's room: the guest must be
     * checked in at this branch.
     */
    public function roomBooking(string $method, ?int $bookingId, int $storeId): ?\App\Models\Booking
    {
        if ($method !== Sale::PAYMENT_ROOM) {
            return null;
        }
        $booking = \App\Models\Booking::with('room')->find($bookingId);
        if ($booking === null || $booking->store_id !== $storeId || $booking->status !== \App\Models\Booking::CHECKED_IN) {
            throw ValidationException::withMessages(['booking_id' => ['Choose a guest who is checked in at this branch.']]);
        }

        return $booking;
    }

    /** Puts the sale on the guest's folio, to pay at check-out. */
    public function chargeRoom(\App\Models\Booking $booking, Sale $sale, int $userId, string $what = 'Meal'): void
    {
        $booking->charges()->create([
            'type' => 'sale',
            'description' => "{$what}: sale #{$sale->id}",
            'amount' => $sale->total,
            'sale_id' => $sale->id,
            'recorded_by' => $userId,
        ]);
    }

    /**
     * An LPO pays only for what it covers (lunch, breakfast, drinks) and
     * for no more lunch plates than it includes. Packing for takeaway is
     * always allowed.
     */
    public function assertLpoCovers(CustomerLpo $lpo, array $priced): void
    {
        $label = 'LPO '.($lpo->number ?: '#'.$lpo->id);
        $plates = 0;
        foreach ($priced as $line) {
            $item = ($line['item_id'] ?? null) ? Item::find($line['item_id']) : null;
            $heading = $line['item_type'] === SaleItem::TYPE_PLATE
                ? 'Lunch'
                : ($item->sell_category ?: ($item->is_drink ? 'Drinks' : 'Other'));
            if ($line['item_type'] === SaleItem::TYPE_PLATE) {
                $plates += $line['qty'];
            }
            if (strcasecmp($heading, 'Packing') === 0 || $lpo->covers($heading)) {
                continue;
            }
            $what = $item?->name ?? 'Plate';
            throw ValidationException::withMessages(['lines' => [
                "{$label} does not cover {$heading} ({$what}). Take payment for it separately.",
            ]]);
        }
        if ($lpo->plates !== null && $plates > 0) {
            $left = $lpo->plates - $lpo->platesUsed();
            if ($plates > $left) {
                throw ValidationException::withMessages(['lines' => [
                    $left <= 0
                        ? "{$label} has no plates left (all {$lpo->plates} used)."
                        : "{$label} has only {$left} plates left: cannot charge {$plates}.",
                ]]);
            }
        }
    }
}
