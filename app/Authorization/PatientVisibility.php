<?php

namespace App\Authorization;

use App\Models\Patient;
use App\Models\User;

/**
 * How much of a patient a user may see (M11-05).
 *  - patients.view: the full record (age, sex, phone, address …) and the profile.
 *  - patients.view_minimal only (e.g. the lab coordinator): name and patient code — just
 *    enough to match work to the right person. No phone, address, age, sex, clinical or
 *    money details, no profile, and patients are found by name or code, not by phone.
 */
final class PatientVisibility
{
    public static function full(?User $user): bool
    {
        return $user !== null && $user->can('patients.view');
    }

    public static function minimal(?User $user): bool
    {
        return $user !== null && ! self::full($user) && $user->can('patients.view_minimal');
    }

    /** How the patient is named on screen for this user. */
    public static function label(Patient $patient, ?User $user): string
    {
        return self::full($user) ? $patient->summary() : $patient->full_name;
    }
}
