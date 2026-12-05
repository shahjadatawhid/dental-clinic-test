<?php

namespace App\Authorization;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Audit entries copy the data that changed, so a clinical change in the audit log is
 * as sensitive as the clinical record itself. Someone with `audit.view` only sees a
 * log if they may also see the underlying records.
 *
 * When a module adds an Auditable model with sensitive data, add its table here.
 */
final class AuditLogAccess
{
    /** @var array<string, string> log name (table) => permission needed to see it */
    public const RESTRICTED = [
        // M03 patient demographics (name, phone, address) and clinical patient data
        'patients' => 'patients.view',
        'patient_alerts' => 'patients.view_clinical',
        'patient_medical_history' => 'patients.view_clinical',
        'patient_consents' => 'patients.view_alerts',
        // M04 appointments (who is coming, when, and why)
        'appointments' => 'appointments.view',
        'waitlist_entries' => 'appointments.view',
        // M05 clinical
        'visits' => 'visits.view',
        'treatments' => 'visits.view',
        'treatment_plans' => 'visits.view',
        'treatment_plan_items' => 'visits.view',
        'tooth_records' => 'visits.view',
        'lab_orders' => 'lab.view',
        'inventory_items' => 'inventory.view',
        'purchases' => 'inventory.view',
        'labs' => 'lab.view',
        'patient_files' => 'visits.view',
        // M06 prescriptions
        'prescriptions' => 'prescriptions.view',
        'prescription_items' => 'prescriptions.view',
        // M07 billing (who owes / paid what)
        'invoices' => 'invoices.view',
        'invoice_items' => 'invoices.view',
        'receipts' => 'payments.view',
        'refunds' => 'payments.view',
        'write_offs' => 'invoices.view',
        'opening_balances' => 'invoices.view',
        // M08 expenses (what was paid, to whom) — found in testing phase 2
        'payment_vouchers' => 'expenses.view',
        'payees' => 'expenses.view',
        // M09 daily closing (cash counts, differences)
        'daily_closings' => 'closing.view',
        'accounting_periods' => 'periods.view',
        // M10 settlements
        'settlements' => 'settlements.view',
        'settlement_plans' => 'settlements.view',
        'settlement_shared_costs' => 'settlements.view',
        // M14 imports (file names and counts of patient / money imports)
        'import_batches' => 'imports.view',
    ];

    /** @return list<string> log names this user may not see */
    public static function hiddenFor(User $user): array
    {
        return array_keys(array_filter(
            self::RESTRICTED,
            fn (string $permission) => ! $user->can($permission),
        ));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scope(Builder $query, User $user): Builder
    {
        $hidden = self::hiddenFor($user);

        return $hidden === []
            ? $query
            : $query->where(fn ($q) => $q->whereNull('log_name')->orWhereNotIn('log_name', $hidden));
    }
}
