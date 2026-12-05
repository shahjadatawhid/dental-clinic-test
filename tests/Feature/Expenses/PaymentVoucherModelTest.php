<?php

use App\Actions\Closing\CloseDay;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-12-04 10:00');
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->vouchers = app(PaymentVouchers::class);
    $this->electricity = ExpenseCategory::where('name', 'Electricity')->sole();
    $this->desco = Payee::create(['name' => 'DESCO', 'type' => 'utility']);
});

afterEach(fn () => Carbon::setTestNow());

function pvInput(array $extra = []): array
{
    return ['payee_id' => test()->desco->id, 'expense_category_id' => test()->electricity->id, 'amount' => '4,250', 'method' => 'cash', 'description' => 'November electricity bill', ...$extra];
}

it('numbers a voucher when written and keeps it as a draft', function () {
    $pv = $this->vouchers->create(pvInput());

    expect($pv->voucher_no)->toBe('PV-2026-000001')
        ->and($pv->status)->toBe(PaymentVoucherStatus::Draft)
        ->and($pv->amount)->toBe('4250.00')
        ->and($pv->payee_name)->toBe('DESCO')
        ->and($pv->voucher_date->toDateString())->toBe('2026-12-04')
        ->and($pv->category->fullName())->toBe('Utilities › Electricity')
        ->and($this->vouchers->create(pvInput())->voucher_no)->toBe('PV-2026-000002');
});

it('takes a typed payee for a one-off payment', function () {
    $pv = $this->vouchers->create(pvInput(['payee_id' => null, 'payee_name' => 'Rickshaw to the lab', 'amount' => '80', 'expense_category_id' => ExpenseCategory::where('name', 'Miscellaneous')->sole()->id]));

    expect($pv->payee_id)->toBeNull()->and($pv->payee_name)->toBe('Rickshaw to the lab');
});

it('keeps the payee name as it was when paid', function () {
    $pv = $this->vouchers->create(pvInput());
    $this->desco->update(['name' => 'DESCO (Dhaka)']);

    expect($pv->fresh()->payee_name)->toBe('DESCO');
});

it('checks what it needs', function () {
    expect(fn () => $this->vouchers->create(pvInput(['payee_id' => null])))->toThrow(ValidationException::class, 'Choose a payee')
        ->and(fn () => $this->vouchers->create(pvInput(['amount' => '0'])))->toThrow(ValidationException::class)
        ->and(fn () => $this->vouchers->create(pvInput(['description' => ''])))->toThrow(ValidationException::class, 'what it was for')
        ->and(fn () => $this->vouchers->create(pvInput(['method' => 'bkash'])))->toThrow(ValidationException::class, 'needs its transaction reference')
        ->and(fn () => $this->vouchers->create(pvInput(['voucher_date' => '2026-12-05'])))->toThrow(ValidationException::class);

    $this->electricity->update(['is_active' => false]);
    expect(fn () => $this->vouchers->create(pvInput()))->toThrow(ValidationException::class, 'in use');
});

it('takes a bKash payment with its TrxID', function () {
    expect($this->vouchers->create(pvInput(['method' => 'bkash', 'reference' => '9AB7CD2EFG']))->method)->toBe(PaymentMethod::Bkash);
});

it('refuses a closed day', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    app(CloseDay::class)->handle('2026-12-03', ['cash' => '0']);
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    expect(fn () => $this->vouchers->create(pvInput(['voucher_date' => '2026-12-03'])))->toThrow(ValidationException::class, 'is closed');
});

it('keeps the bill photo privately', function () {
    $pv = $this->vouchers->create(pvInput(), bill: UploadedFile::fake()->image('desco-bill.jpg', 900, 1200));

    $media = $pv->getFirstMedia('bill');
    expect($media->disk)->toBe('local')->and($media->file_name)->toBe('bill-PV-2026-000001.jpg');
});

it('is written by those who may create vouchers', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    expect(fn () => $this->vouchers->create(pvInput()))->toThrow(AuthorizationException::class);
});

it('records what made it when another module creates it', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $source = $this->desco; // any model will do for the link

    $pv = $this->vouchers->create(pvInput(), source: $source);

    expect($pv->source->is($source))->toBeTrue();
});

it('is never deleted from the database while it has a category or payee', function () {
    $pv = $this->vouchers->create(pvInput());

    expect(fn () => $this->desco->delete())->toThrow(QueryException::class)
        ->and(PaymentVoucher::count())->toBe(1);
});
