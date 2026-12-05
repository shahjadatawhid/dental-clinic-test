<?php

namespace App\Actions\Inventory;

use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Visit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change in stock (M12-02), by staff with inventory.adjust:
 *  - receive: a new batch (batch no., expiry — required when the item tracks expiry —,
 *    unit cost);
 *  - use: taken from the batches oldest-expiry first (FEFO), skipping expired ones;
 *  - adjust: a counted difference, + or −, with a reason;
 *  - expire: what is left of an expired batch is written off.
 * Stock never goes below zero. The item row is locked first, then its batches, so two
 * people using the last boxes at the same moment take turns. Each movement records the
 * item's balance after it; the cached quantities move in the same transaction.
 */
class StockMovements
{
    /** @param  array<string, mixed>  $input  qty, batch_no?, expiry_on?, unit_cost?, received_on?, reason?, purchase_id? */
    public function receive(InventoryItem $item, array $input): StockMovement
    {
        $this->authorize();
        $qty = $this->qty($input['qty'] ?? null);
        $received = isset($input['received_on']) && $input['received_on'] !== '' ? Carbon::parse($input['received_on']) : today();
        $expiry = isset($input['expiry_on']) && $input['expiry_on'] !== '' ? Carbon::parse($input['expiry_on']) : null;
        if ($item->track_expiry && $expiry === null) {
            throw ValidationException::withMessages(['expiry_on' => __(':item tracks expiry — enter the expiry date.', ['item' => $item->name])]);
        }
        if ($received->isFuture()) {
            throw ValidationException::withMessages(['received_on' => __('It can\'t be received in the future.')]);
        }
        $cost = isset($input['unit_cost']) && $input['unit_cost'] !== '' ? Money::normalize((string) $input['unit_cost']) : null;

        return DB::transaction(function () use ($item, $qty, $received, $expiry, $cost, $input) {
            $item = $this->locked($item);
            $batch = StockBatch::create([
                'inventory_item_id' => $item->id,
                'batch_no' => isset($input['batch_no']) ? (trim((string) $input['batch_no']) ?: null) : null,
                'expiry_on' => $expiry?->toDateString(),
                'received_on' => $received->toDateString(),
                'unit_cost' => $cost,
            ]);

            return $this->move($item, $batch, StockMovementType::Receive, $qty, $input['reason'] ?? null, purchaseId: $input['purchase_id'] ?? null);
        });
    }

    /**
     * Take stock out for use, oldest expiry first.
     *
     * @return list<StockMovement> one per batch it came from
     */
    public function use(InventoryItem $item, string|float|int|null $qty, ?string $reason = null, ?int $visitId = null): array
    {
        $this->authorize();
        $want = $this->qty($qty);

        return DB::transaction(function () use ($item, $want, $reason, $visitId) {
            $item = $this->locked($item);

            return $this->takeFefo($item, $want, StockMovementType::Use, $reason, $visitId);
        });
    }

    /**
     * Supplies used on a visit (M12-06): whoever records treatment (visits.create) can take
     * them, on an open visit only. Same FEFO and no-negative rules as use().
     *
     * @return list<StockMovement>
     */
    public function useOnVisit(Visit $visit, InventoryItem $item, string|float|int|null $qty): array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! ($user->can('visits.create') || $user->can('inventory.adjust'))) {
            throw new AuthorizationException;
        }
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages(['qty' => __('This visit is closed.')]);
        }
        $want = $this->qty($qty);

        return DB::transaction(function () use ($item, $want, $visit) {
            $item = $this->locked($item);

            return $this->takeFefo($item, $want, StockMovementType::Use, __('Visit :date', ['date' => $visit->visit_date->format('j M Y')]), $visit->id);
        });
    }

    /**
     * A counted difference: + adds to a batch (the newest, or a new one), − takes oldest
     * expiry first. Needs a reason.
     *
     * @return list<StockMovement>
     */
    public function adjust(InventoryItem $item, string|float|int|null $delta, ?string $reason): array
    {
        $this->authorize();
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('Say why the stock is adjusted.')]);
        }
        $d = $this->number($delta, 'qty');
        if (abs($d) < 0.005) {
            throw ValidationException::withMessages(['qty' => __('Enter how much more or less there is.')]);
        }

        return DB::transaction(function () use ($item, $d, $reason) {
            $item = $this->locked($item);
            if ($d < 0) {
                return $this->takeFefo($item, -$d, StockMovementType::Adjust, $reason, null, includeExpired: true);
            }
            $batch = StockBatch::query()->where('inventory_item_id', $item->id)->latest('received_on')->latest('id')->lockForUpdate()->first()
                ?? StockBatch::create(['inventory_item_id' => $item->id, 'received_on' => today()->toDateString()]);

            return [$this->move($item, $batch, StockMovementType::Adjust, $d, $reason)];
        });
    }

    /** Write off what is left of an expired batch. */
    public function expire(StockBatch $batch, ?string $reason = null): StockMovement
    {
        $this->authorize();

        return DB::transaction(function () use ($batch, $reason) {
            $item = $this->locked($batch->item);
            $batch = StockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $left = (float) $batch->qty_on_hand;
            if ($left <= 0) {
                throw ValidationException::withMessages(['batch' => __('Nothing is left in this batch.')]);
            }
            if (! $batch->isExpired() && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => __('This batch has not expired yet — say why it is thrown away.')]);
            }

            return $this->move($item, $batch, StockMovementType::Expire, -$left, $reason ?: __('Expired :date', ['date' => $batch->expiry_on?->format('j M Y')]));
        });
    }

    /** @return list<StockMovement> */
    private function takeFefo(InventoryItem $item, float $want, StockMovementType $type, ?string $reason, ?int $visitId, bool $includeExpired = false): array
    {
        $batches = StockBatch::query()->where('inventory_item_id', $item->id)->where('qty_on_hand', '>', 0)
            ->when(! $includeExpired, fn ($q) => $q->where(fn ($w) => $w->whereNull('expiry_on')->orWhereDate('expiry_on', '>=', today()->toDateString())))
            ->orderByRaw('expiry_on is null')->orderBy('expiry_on')->orderBy('received_on')->orderBy('id')
            ->lockForUpdate()->get();
        $available = (float) $batches->sum(fn (StockBatch $b) => (float) $b->qty_on_hand);
        if ($want > $available + 0.0001) {
            throw ValidationException::withMessages(['qty' => __('Only :qty left:note.', [
                'qty' => $item->qty($available),
                'note' => ! $includeExpired && (float) $item->qty_on_hand > $available ? ' '.__('(the rest has expired)') : '',
            ])]);
        }

        $moves = [];
        foreach ($batches as $batch) {
            if ($want <= 0.0001) {
                break;
            }
            $part = min($want, (float) $batch->qty_on_hand);
            $moves[] = $this->move($item, $batch, $type, -$part, $reason, $visitId);
            $want -= $part;
        }

        return $moves;
    }

    private function move(InventoryItem $item, StockBatch $batch, StockMovementType $type, float $qty, ?string $reason, ?int $visitId = null, mixed $purchaseId = null): StockMovement
    {
        $batchAfter = round((float) $batch->qty_on_hand + $qty, 2);
        $itemAfter = round((float) $item->qty_on_hand + $qty, 2);
        if ($batchAfter < 0 || $itemAfter < 0) {
            throw ValidationException::withMessages(['qty' => __('Stock can\'t go below zero.')]);
        }
        $batch->forceFill(['qty_on_hand' => number_format($batchAfter, 2, '.', '')])->save();
        $item->forceFill(['qty_on_hand' => number_format($itemAfter, 2, '.', '')])->saveQuietly();

        return StockMovement::create([
            'inventory_item_id' => $item->id,
            'stock_batch_id' => $batch->id,
            'type' => $type,
            'qty' => number_format($qty, 2, '.', ''),
            'balance_after' => number_format($itemAfter, 2, '.', ''),
            'reason' => $reason !== null ? mb_substr(trim($reason), 0, 255) : null,
            'visit_id' => $visitId,
            'purchase_id' => $purchaseId,
            'moved_by' => auth()->id(),
            'moved_at' => now(),
        ]);
    }

    private function locked(InventoryItem $item): InventoryItem
    {
        $item = InventoryItem::query()->lockForUpdate()->findOrFail($item->id);
        if (! $item->is_active) {
            throw ValidationException::withMessages(['qty' => __(':item is not in use.', ['item' => $item->name])]);
        }

        return $item;
    }

    private function qty(mixed $value): float
    {
        $n = $this->number($value, 'qty');
        if ($n <= 0) {
            throw ValidationException::withMessages(['qty' => __('Enter a quantity above zero.')]);
        }

        return $n;
    }

    private function number(mixed $value, string $field): float
    {
        $v = str_replace(',', '', trim((string) $value));
        if ($v === '' || ! is_numeric($v) || abs((float) $v) > 999999) {
            throw ValidationException::withMessages([$field => __('Enter a number, e.g. 10 or 2.5.')]);
        }

        return round((float) $v, 2);
    }

    private function authorize(): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('inventory.adjust')) {
            throw new AuthorizationException;
        }
    }
}
