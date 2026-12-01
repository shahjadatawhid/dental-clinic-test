<?php

namespace App\Console\Commands;

use App\Models\StockBatch;
use App\Models\User;
use App\Notifications\StockAlertsDigest;
use App\Services\StockAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Morning stock email (M12-05) to everyone who records stock (inventory.adjust): items
 * running low, batches expiring soon, batches expired. Nothing to say → no email.
 */
class SendStockAlerts extends Command
{
    protected $signature = 'app:stock-alerts';

    protected $description = 'Email inventory staff what is running low, expiring soon or expired';

    public function handle(StockAlerts $alerts): int
    {
        $batch = fn (StockBatch $b) => __(':item:batch: :qty, :when :date', [
            'item' => $b->item->name,
            'batch' => $b->batch_no ? ', '.__('batch :no', ['no' => $b->batch_no]) : '',
            'qty' => $b->item->qty($b->qty_on_hand),
            'when' => $b->isExpired() ? __('expired') : __('expires'),
            'date' => $b->expiry_on?->format('j M Y'),
        ]);
        $low = $alerts->low()->map(fn ($i) => __(':item: :qty (reorder at :level)', ['item' => $i->name, 'qty' => $i->qty(), 'level' => $i->qty($i->reorder_level)]))->values()->all();
        $expiring = $alerts->expiringSoon()->map($batch)->values()->all();
        $expired = $alerts->expired()->map($batch)->values()->all();

        if ($low === [] && $expiring === [] && $expired === []) {
            $this->info('Nothing to report.');

            return self::SUCCESS;
        }

        $people = User::query()->where('is_active', true)->get()->filter(fn (User $u) => $u->can('inventory.adjust'));
        Notification::send($people, new StockAlertsDigest($low, $expiring, $expired, $alerts->warningDays()));
        $this->info(sprintf('Sent to %d: %d low, %d expiring, %d expired.', $people->count(), count($low), count($expiring), count($expired)));

        return self::SUCCESS;
    }
}
