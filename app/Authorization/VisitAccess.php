<?php

namespace App\Authorization;

use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may write in a visit (M05-07):
 *  - the visit's own doctor (their login is linked to the doctor's staff profile), with
 *    visits.update for notes / visits.create for treatments;
 *  - anyone else only with visits.amend as well (e.g. a senior doctor correcting a
 *    colleague's record) — no role has it by default.
 * Changing a closed visit always needs a reason (AmendVisitNotes).
 */
final class VisitAccess
{
    public static function isOwnVisit(User $user, Visit $visit): bool
    {
        return $visit->doctor()->whereHas('staff', fn ($q) => $q->where('user_id', $user->id))->exists();
    }

    /** May write in this visit, given the basic right (visits.update or visits.create). */
    public static function mayWrite(User $user, Visit $visit, string $permission): bool
    {
        return $user->can($permission) && (self::isOwnVisit($user, $visit) || $user->can('visits.amend'));
    }

    public static function authorize(?User $user, Visit $visit, string $permission): void
    {
        if ($user === null || ! self::mayWrite($user, $visit, $permission)) {
            throw new AuthorizationException(__('Only the visit’s doctor can change this visit.'));
        }
    }
}
