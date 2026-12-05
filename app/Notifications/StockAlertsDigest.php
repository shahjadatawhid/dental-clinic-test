<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The morning stock email (M12-05): what is low, expiring soon, or expired. */
class StockAlertsDigest extends Notification
{
    use Queueable;

    /**
     * @param  list<string>  $low  "Nitrile gloves (M): 3 box (reorder at 5 box)"
     * @param  list<string>  $expiring  "Lidocaine 2% cartridge, batch L-221: 40 cartridge, expires 3 Jan 2027"
     * @param  list<string>  $expired
     */
    public function __construct(public array $low, public array $expiring, public array $expired, public int $days) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Stock: :low low, :expiring expiring soon, :expired expired', ['low' => count($this->low), 'expiring' => count($this->expiring), 'expired' => count($this->expired)]))
            ->greeting(__('Good morning'));
        foreach ([
            [__('Expired — take off the shelf and write off'), $this->expired],
            [__('Expiring within :days days — use these first', ['days' => $this->days]), $this->expiring],
            [__('Running low — reorder'), $this->low],
        ] as [$heading, $lines]) {
            if ($lines !== []) {
                $mail->line('**'.$heading.'**');
                foreach ($lines as $l) {
                    $mail->line('• '.$l);
                }
            }
        }

        return $mail->action(__('Open stock alerts'), route('inventory.alerts'));
    }
}
