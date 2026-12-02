<?php

namespace Database\Seeders;

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\RecordPayment;
use App\Actions\Expenses\ExpenseSetup;
use App\Actions\Expenses\PaymentVouchers;
use App\Actions\Inventory\Purchases;
use App\Actions\Inventory\StockMovements;
use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Actions\Settlements\SavePlan;
use App\Actions\Settlements\SettlementSetup;
use App\Actions\Settlements\SettlementWorkflow;
use App\Actions\Settlements\Statements;
use App\Enums\PayeeType;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Enums\VisitStatus;
use App\Models\Doctor;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use App\Settlements\Presets;
use App\Support\Tooth;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A working clinic's last two months, made up (demo only): day by day, visits with
 * treatments, bills, payments in full, in part or not at all (so there are dues), lab work
 * sent and back, supplies bought and used, running costs paid; then old dues carried over,
 * doctors' settlement plans and last month's statements. Everything goes through the app's
 * own actions, as the right role, on the day it happens, so numbers, balances and audit
 * entries are as real use would leave them.
 *
 *   php artisan migrate:fresh --seed            (everything, from empty)
 */
class DemoActivitySeeder extends Seeder
{
    use GuardsAgainstProduction;

    private const DAYS = 60;

    /** @var array<string, User> */
    private array $as = [];

    public function run(): void
    {
        $this->refuseInProduction();
        if (Invoice::query()->exists()) {
            return;   // demo activity is made only on a fresh database (migrate:fresh --seed)
        }
        mt_srand(2026);
        foreach (RoleName::cases() as $role) {
            $this->as[$role->value] = User::query()->where('email', DevUsersSeeder::emailFor($role))->firstOrFail();
        }

        // The real today, kept aside: inside the loop "today" is the day being played.
        $realToday = Carbon::today();
        $start = $realToday->copy()->subDays(self::DAYS);
        $this->at($start, fn () => $this->setUp());

        $doctors = Doctor::query()->whereHas('staff', fn ($q) => $q->where('is_active', true))->with('staff')->get();
        $procedures = Procedure::query()->where('is_active', true)->get();
        for ($day = $start->copy(); $day->lt($realToday); $day->addDay()) {
            if ($day->isFriday()) {
                continue;   // the clinic's weekly day off
            }
            $this->at($day, fn () => $this->workDay($day->copy(), $doctors, $procedures));
        }

        $this->at($realToday->copy()->subDay(), fn () => $this->afterwards($doctors, $start));
        Carbon::setTestNow();
        auth()->logout();
    }

    /** Labs, suppliers, a first stock purchase. */
    private function setUp(): void
    {
        $this->as(RoleName::LabCoordinator);
        foreach ([['Smile Dental Lab', 'Karim', '01711000401'], ['Pearl Lab', 'Habib', '01811000402']] as [$name, $contact, $phone]) {
            app(SaveLab::class)->handle(null, ['name' => $name, 'contact_person' => $contact, 'phone' => $phone, 'is_active' => true]);
        }

        $this->as(RoleName::Manager);
        $setup = app(ExpenseSetup::class);
        $supplier = $setup->savePayee(null, ['name' => 'Dhaka Dental Supply', 'type' => PayeeType::Supplier->value, 'phone' => '01711000500']);
        foreach ([['Landlord (House 12)', PayeeType::Other], ['DESCO', PayeeType::Utility], ['Link3 Internet', PayeeType::Utility]] as [$name, $type]) {
            $setup->savePayee(null, ['name' => $name, 'type' => $type->value]);
        }

        $this->as(RoleName::InventoryStaff);
        $lines = InventoryItem::query()->where('is_active', true)->get()->map(fn (InventoryItem $i) => [
            'item_id' => $i->id, 'qty' => (string) mt_rand(20, 60), 'unit_cost' => (string) (mt_rand(4, 60) * 10),
            'expiry_on' => $i->track_expiry ? today()->addMonths(mt_rand(2, 18))->toDateString() : null,
        ])->all();
        $this->try(function () use ($supplier, $lines) {
            $purchase = app(Purchases::class)->record(['payee_id' => $supplier->id, 'supplier_bill_no' => 'DDS-1001', 'method' => 'bank', 'lines' => $lines]);
            $this->payVoucher($purchase->payment_voucher_id, 'TT-55021');
        });
    }

    /**
     * @param  Collection<int, Doctor>  $doctors
     * @param  Collection<int, Procedure>  $procedures
     */
    private function workDay(Carbon $day, Collection $doctors, Collection $procedures): void
    {
        $teeth = Tooth::permanent();
        $items = InventoryItem::query()->where('is_active', true)->where('qty_on_hand', '>', 0)->get();

        // New visits today (on top of any from the appointment demo data).
        for ($n = mt_rand(3, 7); $n > 0; $n--) {
            $doctor = $doctors->random();
            $patient = Patient::query()->whereNull('merged_into_id')->inRandomOrder()->first();
            $visit = Visit::query()->create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => $day->toDateString(),
                'chief_complaint' => 'Dental problem (demo)']);
            foreach ($procedures->random(mt_rand(1, 2)) as $p) {
                Treatment::query()->create(['visit_id' => $visit->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'procedure_id' => $p->id,
                    'tooth_number' => $p->is_tooth_specific ? $teeth[array_rand($teeth)] : null, 'catalog_price' => $p->default_price, 'price' => $p->default_price]);
            }
            // Supplies used while the visit is open.
            if ($items->isNotEmpty() && mt_rand(1, 3) === 1) {
                $this->as(RoleName::InventoryStaff);
                $this->try(fn () => app(StockMovements::class)->useOnVisit($visit, $items->random(), '1'));
            }
            $visit->forceFill(['status' => VisitStatus::Closed, 'closed_at' => $day->copy()->setTime(mt_rand(10, 19), 0)])->save();

            // Crowns, bridges and the like go to a lab.
            $prosthetic = $visit->treatments()->whereHas('procedure', fn ($q) => $q->where('category', 'prosthodontic'))->first();
            if ($prosthetic !== null) {
                $this->as(RoleName::LabCoordinator);
                $this->try(function () use ($patient, $visit, $prosthetic, $day) {
                    $order = app(LabOrders::class)->create($patient, ['lab_id' => Lab::query()->inRandomOrder()->value('id'), 'work_type' => 'crown', 'treatment_id' => $prosthetic->id, 'shade' => 'A2'], $visit);
                    app(LabOrders::class)->send($order, $day->toDateString(), $day->copy()->addDays(7)->toDateString());
                });
            }
        }

        // Reception bills every closed visit of the day and takes payment.
        foreach (Visit::query()->where('status', VisitStatus::Closed->value)->whereDate('visit_date', $day->toDateString())->whereDoesntHave('invoices')->get() as $visit) {
            $this->as(RoleName::Receptionist);
            $this->try(function () use ($visit) {
                $bill = app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($visit));
                $roll = mt_rand(1, 100);
                if ($roll <= 70) {
                    $this->pay($bill->patient, $bill->total);
                } elseif ($roll <= 90) {
                    $this->pay($bill->patient, (string) (round((float) $bill->total / 2 / 100) * 100 ?: 100));
                }   // else: left owing
            });
        }

        // Lab work comes back a few days after it was sent.
        $this->as(RoleName::LabCoordinator);
        foreach (LabOrder::query()->where('status', 'sent')->whereDate('sent_on', '<=', $day->copy()->subDays(mt_rand(4, 9))->toDateString())->get() as $order) {
            $this->try(function () use ($order) {
                app(LabOrders::class)->receive($order);
                $order->forceFill(['cost' => (string) (mt_rand(15, 60) * 100)])->save();
            });
        }

        // Running costs.
        $this->as(RoleName::Manager);
        if ($day->day === 1) {
            $this->expense('Rent', 'Landlord (House 12)', '45000', 'bank', 'Rent for '.$day->format('F'));
        }
        if ($day->day === 10) {
            $this->expense('Electricity', 'DESCO', (string) (mt_rand(55, 85) * 100), 'bkash', 'Electricity bill');
            $this->expense('Internet & phone', 'Link3 Internet', '2500', 'bkash', 'Internet');
        }
        if ($day->dayOfWeek === Carbon::SATURDAY) {
            $this->expense('Office & cleaning', null, (string) (mt_rand(8, 20) * 50), 'cash', 'Cleaning materials and tea');
        }
    }

    /**
     * Old dues, settlement plans and last month's statements.
     *
     * @param  Collection<int, Doctor>  $doctors
     */
    private function afterwards(Collection $doctors, Carbon $start): void
    {
        // Dues carried over from before the app.
        $this->as(RoleName::Accountant);
        foreach (Patient::query()->whereNull('merged_into_id')->inRandomOrder()->limit(25)->get() as $patient) {
            $this->try(fn () => app(OpeningBalances::class)->record($patient, ['amount' => (string) (mt_rand(5, 60) * 100), 'as_of' => $start->toDateString(), 'source_ref' => 'Old ledger (demo)']));
        }

        // Settlement plans: one of each common arrangement.
        app(SettlementSetup::class)->saveSettings(['settlements.charge_bkash' => '1.85', 'settlements.charge_card' => '2', 'settlements.doctors_see_own' => true]);
        app(SettlementSetup::class)->saveSharedCost(null, ['name' => 'Director\'s fixed share', 'amount' => '8650', 'per' => 'month', 'split' => 'equal']);
        $presets = ['half_after_costs', 'commission', 'salary_or_commission'];
        foreach ($doctors->values() as $i => $doctor) {
            $preset = $presets[$i % count($presets)];
            $this->try(fn () => app(SavePlan::class)->handle($doctor, [...Presets::all()[$preset]['form'], 'preset' => $preset, 'effective_from' => $start->copy()->startOfMonth()->toDateString(), 'notes' => 'Demo plan']));
        }

        // Last whole month: statements made, approved, and the first one paid.
        $from = today()->subMonthNoOverflow()->startOfMonth();
        $made = [];
        $this->try(function () use ($from, &$made) {
            $made = app(Statements::class)->generateAll($from, $from->copy()->endOfMonth())['made'];
        });
        foreach ($made as $i => $statement) {
            $this->as(RoleName::Owner);
            $this->try(fn () => app(SettlementWorkflow::class)->approve($statement));
            if ($i === 0 && (float) $statement->payable > 0) {
                $this->as(RoleName::Accountant);
                $this->try(function () use ($statement) {
                    $voucher = app(SettlementWorkflow::class)->writeVoucher($statement, ['method' => 'cash']);
                    $this->payVoucher($voucher->id);
                });
            }
        }
    }

    private function pay(Patient $patient, string $amount): void
    {
        $method = ['cash', 'cash', 'cash', 'bkash', 'card'][mt_rand(0, 4)];
        app(RecordPayment::class)->handle($patient, ['methods' => [[
            'method' => $method, 'amount' => $amount, 'reference' => $method === 'cash' ? null : 'TRX'.mt_rand(100000, 999999),
        ]]]);
    }

    private function expense(string $category, ?string $payee, string $amount, string $method, string $description): void
    {
        $this->try(function () use ($category, $payee, $amount, $method, $description) {
            $voucher = app(PaymentVouchers::class)->create([
                'expense_category_id' => ExpenseCategory::query()->where('name', $category)->value('id'),
                'payee_id' => $payee ? Payee::query()->where('name', $payee)->value('id') : null,
                'payee_name' => $payee ? null : 'Shop (cash)',
                'amount' => $amount, 'method' => $method,
                'reference' => $method === 'cash' ? null : 'TRX'.mt_rand(100000, 999999),
                'description' => $description,
            ]);
            $this->payVoucher($voucher->id);
        });
    }

    /** The manager approves and pays a voucher. */
    private function payVoucher(?int $id, ?string $reference = null): void
    {
        if ($id === null) {
            return;
        }
        $this->as(RoleName::Manager);
        $voucher = PaymentVoucher::query()->findOrFail($id);
        if ($reference !== null && blank($voucher->reference)) {
            $voucher->forceFill(['reference' => $reference])->save();
        }
        if ($voucher->status === PaymentVoucherStatus::Draft) {
            $voucher = app(PaymentVouchers::class)->approve($voucher);
        }
        if ($voucher->method->needsReference() && blank($voucher->reference)) {
            $voucher->forceFill(['reference' => 'TRX'.mt_rand(100000, 999999)])->save();
        }
        app(PaymentVouchers::class)->pay($voucher->fresh());
    }

    /** Run as if it were this day, mid-morning. */
    private function at(Carbon $day, callable $work): void
    {
        Carbon::setTestNow($day->copy()->setTime(10, 0));
        $work();
    }

    private function as(RoleName $role): void
    {
        auth()->setUser($this->as[$role->value]);
    }

    /** A step the app may refuse by its own rules (e.g. nothing left to bill) is skipped. */
    private function try(callable $step): void
    {
        try {
            $step();
        } catch (ValidationException) {
            // the app refused this step by its own rules; the demo carries on
        }
    }
}
