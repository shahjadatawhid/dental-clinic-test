<?php

namespace App\Navigation;

use App\Models\User;

/**
 * The sidebar menu. Each module adds its screens here; an item is shown only to
 * users who have at least one of its permissions, and a section only when it has
 * at least one visible item.
 *
 * Hiding a link is a convenience, not security: every route must still have its
 * own `permission:` middleware (tests/Feature/Authorization/RouteAccessTest.php checks this).
 */
final class Menu
{
    /** @return list<array{heading: string|null, items: list<MenuItem>}> */
    public static function sections(): array
    {
        return [
            [
                'heading' => null,
                'items' => [
                    new MenuItem('Dashboard', 'home', 'dashboard', 'dashboard'),
                ],
            ],

            // Clinic modules (M04–M13) add their sections / items here.
            [
                'heading' => 'Front desk',
                'items' => [
                    new MenuItem('Today\'s queue', 'queue-list', 'appointments.queue', 'appointments.queue', ['appointments.view']),
                    new MenuItem('My queue', 'user-circle', 'appointments.my-queue', 'appointments.my-queue', ['appointments.view', 'appointments.view_own']),
                    new MenuItem('Appointments', 'calendar', 'appointments.calendar', 'appointments.calendar', ['appointments.view', 'appointments.view_own']),
                    new MenuItem('Waitlist', 'clock', 'appointments.waitlist', 'appointments.waitlist', ['appointments.view']),
                    new MenuItem('Patients', 'user-group', 'patients.index', 'patients.*', ['patients.view', 'patients.view_minimal']),
                    new MenuItem('Possible duplicates', 'document-duplicate', 'patients.duplicates', 'patients.duplicates', ['patients.merge']),
                ],
            ],

            [
                'heading' => 'Billing',
                'items' => [
                    new MenuItem('Bills', 'banknotes', 'billing.invoices', 'billing.invoice*', ['invoices.view']),
                    new MenuItem('Dues', 'clock', 'billing.dues', 'billing.dues', ['invoices.view']),
                    new MenuItem('Refunds & write-offs', 'arrow-uturn-left', 'billing.refunds', 'billing.refunds', ['refunds.request', 'refunds.approve']),
                    new MenuItem('Daily closing', 'lock-closed', 'closing.index', 'closing.index', ['closing.view']),
                    new MenuItem('Accounting periods', 'calendar', 'closing.periods', 'closing.periods', ['periods.view']),
                ],
            ],

            [
                'heading' => 'Expenses',
                'items' => [
                    new MenuItem('Expenses', 'chart-pie', 'expenses.index', 'expenses.index', ['expenses.view']),
                    new MenuItem('Payment vouchers', 'document-minus', 'expenses.vouchers', 'expenses.voucher*', ['expenses.view']),
                    new MenuItem('Expense setup', 'tag', 'expenses.setup', 'expenses.setup', ['expenses.view']),
                ],
            ],

            [
                'heading' => 'Reports',
                'items' => [
                    new MenuItem('Collection', 'chart-bar', 'reports.collection', 'reports.collection', ['reports.daily']),
                    new MenuItem('Appointments report', 'presentation-chart-line', 'reports.appointments', 'reports.appointments', ['reports.daily']),
                    new MenuItem('Income', 'arrow-trending-up', 'reports.income', 'reports.income', ['reports.finance']),
                    new MenuItem('Income vs expenses', 'scale', 'reports.cash-flow', 'reports.cash-flow', ['reports.finance']),
                    new MenuItem('Discounts, refunds & voids', 'shield-exclamation', 'reports.adjustments', 'reports.adjustments', ['reports.finance']),
                    new MenuItem('Follow-ups', 'phone-arrow-up-right', 'reports.follow-ups', 'reports.follow-ups', ['reports.daily']),
                    new MenuItem('Lab report', 'beaker', 'reports.labs', 'reports.labs', ['lab.view']),
                    new MenuItem('Stock report', 'archive-box', 'reports.stock', 'reports.stock', ['inventory.view']),
                    new MenuItem('Settlement summary', 'calculator', 'reports.settlements', 'reports.settlements', ['settlements.view']),
                    new MenuItem('Before go-live', 'archive-box-arrow-down', 'reports.history', 'reports.history', ['reports.finance']),
                ],
            ],

            [
                'heading' => 'Clinical',
                'items' => [
                    new MenuItem('Procedures', 'clipboard-document-check', 'procedures.index', 'procedures.*', ['procedures.view']),
                    new MenuItem('Medicines', 'beaker', 'medicines.index', 'medicines.*', ['medicines.view']),
                ],
            ],

            [
                'heading' => 'Doctor settlements',
                'items' => [
                    new MenuItem('Statements', 'calculator', 'settlements.statements', 'settlements.statement*', ['settlements.view']),
                    new MenuItem('Settlement plans', 'document-text', 'settlements.plans', 'settlements.plan*', ['settlements.view']),
                    new MenuItem('Settlement settings', 'adjustments-horizontal', 'settlements.settings', 'settlements.settings', ['settlements.view']),
                    new MenuItem('My settlements', 'wallet', 'settlements.mine', 'settlements.mine', ['settlements.view_own']),
                ],
            ],

            [
                'heading' => 'Lab',
                'items' => [
                    new MenuItem('Lab orders', 'truck', 'lab.orders', 'lab.orders', ['lab.view']),
                    new MenuItem('Lab bills due', 'banknotes', 'lab.bills', 'lab.bills', ['lab.view_cost']),
                    new MenuItem('Labs', 'beaker', 'lab.labs', 'lab.labs', ['lab.view']),
                ],
            ],

            [
                'heading' => 'Stock',
                'items' => [
                    new MenuItem('Stock', 'archive-box', 'inventory.items', 'inventory.items', ['inventory.view']),
                    new MenuItem('Purchases', 'shopping-cart', 'inventory.purchases', 'inventory.purchases', ['inventory.view']),
                    new MenuItem('Stock count', 'clipboard-document-check', 'inventory.count', 'inventory.count', ['inventory.adjust']),
                    new MenuItem('Alerts', 'bell-alert', 'inventory.alerts', 'inventory.alerts', ['inventory.view']),
                ],
            ],

            [
                'heading' => 'Staff & schedules',
                'items' => [
                    new MenuItem('Staff', 'identification', 'staff.index', 'staff.*', ['staff.view']),
                    new MenuItem('Rooms & chairs', 'building-office', 'rooms.index', 'rooms.*', ['staff.view']),
                    new MenuItem('Doctor schedules', 'calendar-days', 'schedules.index', 'schedules.*', ['schedules.view']),
                    new MenuItem('Clinic holidays', 'sun', 'holidays.index', 'holidays.*', ['schedules.view']),
                ],
            ],

            [
                'heading' => 'Administration',
                'items' => [
                    new MenuItem('Users', 'users', 'admin.users.index', 'admin.users.*', ['users.view']),
                    new MenuItem('Roles & permissions', 'shield-check', 'admin.roles.index', 'admin.roles.*', ['roles.view']),
                    new MenuItem('Clinic settings', 'cog-6-tooth', 'admin.settings.index', 'admin.settings.*', ['settings.view']),
                    new MenuItem('Audit history', 'clipboard-document-list', 'admin.audit.index', 'admin.audit.*', ['audit.view']),
                    new MenuItem('Import data', 'arrow-up-tray', 'imports.index', 'imports.*', ['imports.view']),
                ],
            ],
        ];
    }

    /** @return list<array{heading: string|null, items: list<MenuItem>}> sections with only the items this user may open */
    public static function for(User $user): array
    {
        $visible = [];
        $isDoctor = $user->isDoctor();

        foreach (self::sections() as $section) {
            $items = array_values(array_filter($section['items'], fn (MenuItem $item) => $item->visibleTo($user)));
            // A doctor sees their own queue; anyone else picks a doctor there.
            $items = array_map(fn (MenuItem $item) => $item->route === 'appointments.my-queue' && ! $isDoctor
                ? new MenuItem('Doctor queues', $item->icon, $item->route, $item->active, $item->permissions)
                : $item, $items);

            if ($items !== []) {
                $visible[] = ['heading' => $section['heading'], 'items' => $items];
            }
        }

        return $visible;
    }
}
