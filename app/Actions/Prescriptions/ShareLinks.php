<?php

namespace App\Actions\Prescriptions;

use App\Enums\PrescriptionStatus;
use App\Enums\ShareChannel;
use App\Models\Prescription;
use App\Models\PrescriptionShare;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Expiring share links for a prescription (M06-06).
 *
 *  - Made by staff who may print (prescriptions.print), for the current prescription only.
 *  - The token is random (48 characters) and only its SHA-256 hash is stored, so the link
 *    is shown once, when it is made; a lost link is replaced by making a new one.
 *  - Valid for setting('prescriptions.share_link_days') days; can be revoked sooner.
 *  - It stops working as soon as the prescription is cancelled or replaced.
 */
class ShareLinks
{
    /** @return array{share: PrescriptionShare, url: string} */
    public function create(Prescription $rx): array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('prescriptions.print')) {
            throw new AuthorizationException;
        }
        if ($rx->status !== PrescriptionStatus::Issued) {
            throw ValidationException::withMessages(['share' => __('Only the current prescription can be shared.')]);
        }

        $token = Str::random(48);
        $share = DB::transaction(function () use ($rx, $token) {
            $share = PrescriptionShare::create([
                'prescription_id' => $rx->id,
                'channel' => ShareChannel::Link,
                'token_hash' => self::hash($token),
                'expires_at' => now()->addDays((int) setting('prescriptions.share_link_days')),
                'shared_by' => auth()->id(),
                'shared_at' => now(),
            ]);
            Audit::record('shared', $rx, "Share link made for {$rx->prescription_no}", ['share_id' => $share->id, 'expires_at' => $share->expires_at?->toIso8601String()]);

            return $share;
        });

        return ['share' => $share, 'url' => route('prescriptions.shared', $token)];
    }

    public function revoke(PrescriptionShare $share): PrescriptionShare
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('prescriptions.print')) {
            throw new AuthorizationException;
        }
        if ($share->channel === ShareChannel::Link && $share->revoked_at === null) {
            $share->forceFill(['revoked_at' => now()])->save();
            Audit::record('share_revoked', $share->prescription, "Share link for {$share->prescription->prescription_no} revoked", ['share_id' => $share->id]);
        }

        return $share;
    }

    /**
     * The link's prescription and why it may not be shown (null = show it).
     *
     * @return array{share: PrescriptionShare|null, problem: 'not_found'|'expired'|'revoked'|'withdrawn'|null}
     */
    public function resolve(string $token): array
    {
        $share = strlen($token) === 48
            ? PrescriptionShare::query()->with('prescription')->where('token_hash', self::hash($token))->where('channel', ShareChannel::Link->value)->first()
            : null;

        $problem = match (true) {
            $share === null => 'not_found',
            $share->revoked_at !== null => 'revoked',
            $share->expires_at === null || $share->expires_at->isPast() => 'expired',
            $share->prescription->status !== PrescriptionStatus::Issued => 'withdrawn',
            default => null,
        };

        return ['share' => $share, 'problem' => $problem];
    }

    /** Count an opening of a valid link. */
    public function opened(PrescriptionShare $share): void
    {
        PrescriptionShare::query()->whereKey($share->id)->update([
            'first_opened_at' => $share->first_opened_at ?? now(),
            'last_opened_at' => now(),
            'open_count' => DB::raw('open_count + 1'),
        ]);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
