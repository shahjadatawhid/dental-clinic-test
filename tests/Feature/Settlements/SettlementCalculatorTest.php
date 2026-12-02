<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Settlements\SavePlan;
use App\Actions\Settlements\SettlementSetup;
use App\Enums\PayeeType;
use App\Enums\RoleName;
use App\Enums\StockMovementType;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Payee;
use App\Models\PaymentAllocation;
use App\Models\PaymentVoucher;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Models\Refund;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use App\Settlements\Presets;
use App\Settlements\SettlementCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/*
 * M10-03, worked by hand. One made-up week, 4–10 Jan 2025, at a clinic with two doctors:
 *
 *   Dr. Rahman (A)                           Dr. Sultana (B)
 *   Bill 1 (Rahim, 4 Jan): Scaling 1,500 + Root canal 8,000 = 9,500, paid in cash on 5 Jan
 *   Bill 2 (Karima, 6 Jan): Filling 1,200 (A) + Consultation 300 (B) = 1,500; 1,000 paid by bKash on 6 Jan
 *                                            → A's part 1,000 × 1,200/1,500 = 800, B's 200
 *   Bill 3 (Nasir, 7 Jan): Consultation 300 (B), paid in cash on 7 Jan
 *   Lab work for A, back on 8 Jan: 3,000
 *
 *   A collected 9,500 + 800 = 10,300; B collected 200 + 300 = 500.
 */

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    Model::unguard();

    $this->a = Doctor::factory()->create();
    $this->b = Doctor::factory()->create();
    $proc = fn (string $name, string $category, string $price) => Procedure::factory()->create(['name' => $name, 'category' => $category, 'default_price' => $price]);
    $this->scaling = $proc('Scaling', 'preventive', '1500');
    $this->rct = $proc('Root canal', 'endodontic', '8000');
    $this->filling = $proc('Filling', 'restorative', '1200');
    $this->consult = $proc('Consultation', 'consultation', '300');

    $bill = function (string $date, array $items) {
        $total = array_sum(array_map(fn ($i) => (float) $i[2], $items));
        $invoice = Invoice::query()->create(['patient_id' => Patient::factory()->create()->id, 'invoice_date' => $date, 'status' => 'issued',
            'invoice_no' => 'INV-'.uniqid(), 'subtotal' => $total, 'total' => $total, 'balance' => $total]);
        foreach ($items as [$doctor, $procedure, $amount]) {
            InvoiceItem::query()->create(['invoice_id' => $invoice->id, 'doctor_id' => $doctor->id, 'procedure_id' => $procedure->id,
                'description' => $procedure->name, 'qty' => 1, 'unit_price' => $amount, 'line_total' => $amount]);
        }

        return $invoice;
    };
    $this->pay = function (Invoice $invoice, string $date, string $amount, string $method = 'cash') {
        $receipt = Receipt::query()->create(['voucher_no' => 'RV-'.uniqid(), 'patient_id' => $invoice->patient_id, 'receipt_date' => $date, 'amount' => $amount, 'status' => 'issued']);
        ReceiptMethod::query()->create(['receipt_id' => $receipt->id, 'method' => $method, 'amount' => $amount]);
        PaymentAllocation::query()->create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => $amount]);

        return $receipt;
    };
    $this->bill = $bill;

    $this->bill1 = $bill('2025-01-04', [[$this->a, $this->scaling, '1500'], [$this->a, $this->rct, '8000']]);
    ($this->pay)($this->bill1, '2025-01-05', '9500');
    $bill2 = $bill('2025-01-06', [[$this->a, $this->filling, '1200'], [$this->b, $this->consult, '300']]);
    ($this->pay)($bill2, '2025-01-06', '1000', 'bkash');
    $bill3 = $bill('2025-01-07', [[$this->b, $this->consult, '300']]);
    ($this->pay)($bill3, '2025-01-07', '300');

    $lab = Lab::query()->create(['name' => 'Smile Lab', 'payee_id' => Payee::query()->create(['name' => 'Smile Lab', 'type' => PayeeType::Lab->value])->id]);
    LabOrder::query()->create(['order_no' => 'LAB-2025-00001', 'patient_id' => $this->bill1->patient_id, 'doctor_id' => $this->a->id, 'lab_id' => $lab->id,
        'work_type' => 'crown', 'status' => 'received', 'sent_on' => '2025-01-04', 'received_on' => '2025-01-08', 'cost' => '3000']);

    Model::reguard();

    $this->plan = fn (Doctor $doctor, string $preset, array $more = []) => app(SavePlan::class)->handle($doctor, [...Presets::all()[$preset]['form'], 'preset' => $preset, 'effective_from' => '2025-01-01', ...$more]);
    $this->settle = fn (Doctor $doctor, string $from = '2025-01-04', string $to = '2025-01-10') => app(SettlementCalculator::class)->calculate($doctor, Carbon::parse($from), Carbon::parse($to));
});

it('half after costs: lab and a shared weekly cost come off before the 50/50 split', function () {
    ($this->plan)($this->a, 'half_after_costs');
    ($this->plan)($this->b, 'half_after_costs');
    app(SettlementSetup::class)->saveSharedCost(null, ['name' => "Director's share", 'amount' => '2162.50', 'per' => 'week', 'split' => 'equal']);

    $r = ($this->settle)($this->a);

    // (10,300 − 3,000 lab − 1,081.25 half the director's share) ÷ 2 = 3,109.375 → 3,109.37
    expect($r['totals'])->toBe([
        'income' => '10300.00',
        'deductions_shared' => '-4081.25',
        'deductions_doctor' => '0.00',
        'share' => '3109.37',
        'payable' => '3109.37',
        'clinic_part' => '7190.63',
    ])->and(collect($r['lines'])->where('kind', 'collected')->pluck('amount')->all())->toBe([150000, 800000, 80000]);
});

it('commission: 30% of what is collected, the doctor paying their own lab work', function () {
    ($this->plan)($this->a, 'commission');

    $r = ($this->settle)($this->a);

    // 30% × 10,300 = 3,090 − 3,000 lab = 90
    expect($r['totals'])->toMatchArray(['income' => '10300.00', 'share' => '3090.00', 'deductions_doctor' => '-3000.00', 'payable' => '90.00']);
});

it('salary or commission: tops the commission up to the monthly minimum', function () {
    ($this->plan)($this->a, 'salary_or_commission');

    $r = ($this->settle)($this->a, '2025-01-01', '2025-01-31');

    expect($r['totals'])->toMatchArray(['share' => '40000.00', 'payable' => '40000.00'])
        ->and(collect($r['lines'])->firstWhere('kind', 'minimum')['amount'])->toBe(4000000 - 309000);
});

it('salary: a weekly statement gets 7/30 of the monthly salary', function () {
    ($this->plan)($this->a, 'salary');

    expect(($this->settle)($this->a)['totals']['payable'])->toBe('9333.33');   // 40,000 × 7 ÷ 30
});

it('per procedure: a fixed amount for each one done', function () {
    $extraction = Procedure::factory()->create(['name' => 'Extraction', 'category' => 'surgery']);
    $visit = Visit::factory()->create(['doctor_id' => $this->a->id, 'visit_date' => '2025-01-06', 'status' => 'closed']);
    Treatment::factory()->count(2)->create(['visit_id' => $visit->id, 'procedure_id' => $extraction->id]);
    Treatment::factory()->create(['visit_id' => $visit->id, 'procedure_id' => $extraction->id, 'status' => 'voided']);
    ($this->plan)($this->a, 'per_procedure', ['per_procedure' => [['procedure_id' => (string) $extraction->id, 'amount' => '500']]]);

    $r = ($this->settle)($this->a);

    expect($r['totals']['payable'])->toBe('1000.00')
        ->and(collect($r['lines'])->firstWhere('kind', 'per_procedure')['description'])->toBe('2 × Extraction at ৳500');
});

it('uses a procedure\'s own rate before its category\'s and the usual one', function () {
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'overrides' => [
        ['category' => 'preventive', 'procedure_id' => '', 'rate' => '20'],
        ['category' => '', 'procedure_id' => (string) $this->rct->id, 'rate' => '40'],
    ]]);

    // Scaling 1,500 × 20% + Root canal 8,000 × 40% + Filling 800 × 30% = 300 + 3,200 + 240
    expect(($this->settle)($this->a)['totals']['payable'])->toBe('3740.00');
});

it('leaves out categories outside the plan and procedures that do not count', function () {
    $this->scaling->forceFill(['is_settlement_eligible' => false])->save();
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'scope' => 'except', 'scope_categories' => ['endodontic']]);

    expect(($this->settle)($this->a)['totals']['income'])->toBe('800.00');   // only the filling
});

it('takes refunds paid in the period off the income, line by line', function () {
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic']);
    Model::unguard();
    $voucher = PaymentVoucher::factory()->create(['voucher_date' => '2025-01-09', 'amount' => '500']);
    Refund::query()->create(['patient_id' => $this->bill1->patient_id, 'receipt_id' => Receipt::query()->first()->id, 'invoice_id' => $this->bill1->id,
        'amount' => '500', 'method' => 'cash', 'reason' => 'Overcharged', 'status' => 'paid', 'requested_on' => '2025-01-09', 'payment_voucher_id' => $voucher->id]);
    Model::reguard();

    $r = ($this->settle)($this->a);

    // 500 back on the 9,500 bill: 78.95 off scaling, 421.05 off the root canal.
    expect($r['totals']['income'])->toBe('9800.00')
        ->and(collect($r['lines'])->where('kind', 'refund')->pluck('amount')->all())->toBe([-7895, -42105])
        ->and($r['totals']['payable'])->toBe('2939.99');   // 3,090 − 23.69 − 126.32
});

it('counts bills issued in the period when the plan says so', function () {
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'basis' => 'billed']);

    expect(($this->settle)($this->a)['totals']['income'])->toBe('10700.00');   // 1,500 + 8,000 + 1,200, paid or not
});

it('takes the bKash charge off the doctor\'s bKash income', function () {
    app(SettlementSetup::class)->saveSettings(['settlements.charge_bkash' => '2']);
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'payment_charges' => 'doctor']);

    $r = ($this->settle)($this->a);

    expect(collect($r['lines'])->firstWhere('kind', 'charges')['amount'])->toBe(-1600)   // 2% of 800
        ->and($r['totals']['payable'])->toBe('3074.00');
});

it('counts materials used on the doctor\'s visits at their batch cost', function () {
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $item = app(SaveItem::class)->handle(null, ['name' => 'Composite', 'category' => 'material', 'unit' => 'syringe']);
    Model::unguard();
    $batch = StockBatch::query()->create(['inventory_item_id' => $item->id, 'received_on' => '2025-01-01', 'unit_cost' => '450']);
    $visit = Visit::factory()->create(['doctor_id' => $this->a->id, 'visit_date' => '2025-01-06']);
    StockMovement::query()->create(['inventory_item_id' => $item->id, 'stock_batch_id' => $batch->id, 'type' => StockMovementType::Use->value,
        'qty' => '-2', 'balance_after' => '0', 'visit_id' => $visit->id, 'moved_at' => '2025-01-06 11:00']);
    Model::reguard();
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'materials' => 'doctor']);

    expect(collect(($this->settle)($this->a)['lines'])->firstWhere('kind', 'materials')['amount'])->toBe(-90000);
});

it('splits a shared cost by income when the clinic chooses', function () {
    ($this->plan)($this->a, 'half_after_costs', ['lab_cost' => 'clinic']);
    ($this->plan)($this->b, 'half_after_costs');
    app(SettlementSetup::class)->saveSharedCost(null, ['name' => 'Rent share', 'amount' => '2162.50', 'per' => 'week', 'split' => 'by_income']);

    // A earned 10,300 of the 10,800: 2,162.50 × 10,300 ÷ 10,800 = 2,062.38
    expect(collect(($this->settle)($this->a)['lines'])->firstWhere('kind', 'shared_cost')['amount'])->toBe(-206238);
});

it('uses the old rate before a change and the new one after', function () {
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic']);
    ($this->plan)($this->a, 'commission', ['lab_cost' => 'clinic', 'percent' => '40', 'effective_from' => '2025-01-07']);
    $bill4 = ($this->bill)('2025-01-08', [[$this->a, $this->filling, '1000']]);
    ($this->pay)($bill4, '2025-01-08', '1000');

    // 9,500 on 5 Jan and 800 on 6 Jan at 30%; 1,000 on 8 Jan at 40%
    expect(($this->settle)($this->a)['totals']['payable'])->toBe('3490.00');
});

it('says which days have no plan', function () {
    ($this->plan)($this->a, 'commission', ['effective_from' => '2025-01-07']);

    $r = ($this->settle)($this->a);

    expect($r['notes'])->toBe(['No plan from 4 Jan 2025 to 6 Jan 2025; nothing is counted for those days.'])
        ->and($r['totals']['income'])->toBe('0.00');
});
