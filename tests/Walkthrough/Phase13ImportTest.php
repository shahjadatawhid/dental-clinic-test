<?php

use App\Enums\ImportBatchStatus;
use App\Enums\RoleName;
use App\Imports\ImporterRegistry;
use App\Imports\ValueParser;
use App\Models\Doctor;
use App\Models\ImportBatch;
use App\Models\ImportTemplate;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\LegacyTransaction;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\User;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/*
 * Test plan, phase 13 (docs/testing/test-plan.md): bringing a clinic's old lists in — the
 * import cards per role, samples, the five steps (file, columns, values, options, check),
 * running, the error file, importing again, checking against the file, duplicates, undo,
 * Bangla columns, an Excel file with a title row, and income and expenses before go-live.
 * On the QA database, rolled back; files go to a fake disk.
 */
uses(TestCase::class, DatabaseTransactions::class);

// A clinic's own patient list: a placeholder row, a bad mobile, one listed twice and one gender
// written in a way the app has to be told about.
const P13_PATIENTS = "PATIENT ID,PATIENT NAME,MOBILE ,Sex,Age,Address\n"
    ."OLD-0000,NO PATIENT,,,,\n"
    ."OLD-1001,Tahmina Rashid,1991001001,F,29,Uttara\n"
    ."OLD-1002,Mizanur Karim,1991001002,M,41,Mirpur\n"
    ."OLD-1003,Sabina Yasmin,12345,F,35,Banani\n"
    ."OLD-1004,Arif Hossain,1991001004,Male,52,Badda\n"
    ."OLD-1005,Lipi Akter,1991001005,Fe,23,Rampura\n"
    ."OLD-1002,Mizanur Karim,1991001002,M,41,Mirpur\n";

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    Storage::fake('local');
    $this->as = function (RoleName $role): User {
        $user = User::query()->where('email', DevUsersSeeder::emailFor($role))->firstOrFail();
        $this->actingAs($user);

        return $user;
    };
    ($this->as)(RoleName::Manager);
});

function p13Upload(string $importer, string $csv, string $name = 'list.csv'): ImportBatch
{
    Volt::test('imports.index')->call('start', $importer)
        ->set('file', UploadedFile::fake()->createWithContent($name, $csv))->call('upload')->assertHasNoErrors();

    return ImportBatch::query()->where('importer', $importer)->latest('id')->firstOrFail();
}

/** Columns as suggested, every value as guessed (with overrides), the options, then the check. */
function p13Check(ImportBatch $batch, array $values = [], array $skip = [], string $onExisting = 'skip')
{
    $c = Volt::test('imports.show', ['batch' => $batch])->call('saveColumns')->assertHasNoErrors();
    if ($c->get('step') === 'values') {
        $list = $c->get('values');
        foreach ($values as $field => $choices) {
            foreach ($list[$field] as $i => $v) {
                if (array_key_exists($v['key'], $choices)) {
                    $list[$field][$i]['choice'] = $choices[$v['key']];
                }
            }
        }
        $c->set('values', $list)->call('saveValues')->assertHasNoErrors();
    }

    return $c->set('onExisting', $onExisting)->set('skip', $skip)->call('saveOptions')->assertHasNoErrors()->assertSet('step', 'check');
}

const P13_SKIP_PLACEHOLDER = [['column' => '0', 'op' => 'starts', 'value' => 'OLD-0000']];

it('13.1 shows what each role may import', function () {
    $keys = fn (RoleName $r) => array_keys(app(ImporterRegistry::class)->availableTo(($this->as)($r)));

    expect($keys(RoleName::Manager))->toContain('patients', 'doctors', 'staff', 'procedures', 'labs')
        ->and($keys(RoleName::Accountant))->toContain('patient-dues', 'income-history', 'expense-history')->not->toContain('patients')
        ->and($keys(RoleName::InventoryStaff))->toBe(['payees', 'stock-items'])   // suppliers too
        ->and($keys(RoleName::Receptionist))->toBe([]);

    ($this->as)(RoleName::Manager);
    $this->get(route('imports.index'))->assertOk()->assertSee('Patients')->assertSee('Download a sample');
});

it('13.2 gives a sample with the column names and example rows', function () {
    $csv = $this->get(route('imports.sample', 'patients'))->assertOk()->streamedContent();

    expect($csv)->toContain('Name')->toContain('Mobile')->toContain('Rahim Uddin');
});

it('13.3–13.4 uploads a file and matches every column by itself; a required one cannot be left out', function () {
    $batch = p13Upload('patients', P13_PATIENTS);
    expect($batch->mapping)->toBe([0 => 'legacy_code', 1 => 'full_name', 2 => 'phone', 3 => 'gender', 4 => 'age_years', 5 => 'address']);

    Volt::test('imports.show', ['batch' => $batch])->set('mapping.1', '')->call('saveColumns')->assertHasErrors('wizard')->assertSee('Choose a column for: Name.')
        ->set('mapping.1', 'full_name')->set('mapping.5', 'occupation')->call('saveColumns')->assertHasNoErrors();
    expect($batch->fresh()->mapping[5])->toBe('occupation');
});

it('13.5–13.7 asks what each value means, leaves rows out by a rule, and checks without saving', function () {
    $before = Patient::query()->count();
    $batch = p13Upload('patients', P13_PATIENTS);

    $c = Volt::test('imports.show', ['batch' => $batch])->call('saveColumns')->assertSet('step', 'values')
        ->assertSee('Leave blank')->assertSee('Skip these rows');
    $guess = collect($c->get('values')['gender'])->pluck('choice', 'key')->all();
    expect($guess)->toMatchArray(['f' => 'female', 'm' => 'male', 'male' => 'male']);

    $c = p13Check($batch, ['gender' => ['fe' => 'female']], P13_SKIP_PLACEHOLDER);
    expect($c->get('preview'))->toMatchArray(['total' => 7, 'new' => 4, 'existing' => 0, 'repeated' => 1, 'skipped' => 1, 'failed' => 1])
        ->and($c->get('preview')['errors'][0]['row'])->toBe(5);
    $c->assertSee('Start import');
    expect(Patient::query()->count())->toBe($before);
});

it('13.8 saves a mapping and uses it for the next file', function () {
    $batch = p13Upload('patients', P13_PATIENTS);
    Volt::test('imports.show', ['batch' => $batch])->set('mapping.5', 'occupation')->call('saveColumns')
        ->set('templateName', 'Old register')->call('saveTemplate')->assertHasNoErrors();
    $template = ImportTemplate::query()->where('name', 'Old register')->sole();

    $next = p13Upload('patients', "Address,PATIENT NAME,PATIENT ID\nUttara,Rubina Haque,OLD-2001\n");
    Volt::test('imports.show', ['batch' => $next])->assertSee('Old register')->call('useTemplate', $template->id)->assertHasNoErrors();
    expect($next->fresh()->mapping)->toBe([0 => 'occupation', 1 => 'full_name', 2 => 'legacy_code']);
});

it('13.9–13.11 imports, gives the rows with errors, takes the fixed rows and adds nothing twice', function () {
    $batch = p13Upload('patients', P13_PATIENTS);
    p13Check($batch, ['gender' => ['fe' => 'female']], P13_SKIP_PLACEHOLDER)->call('start')
        ->assertSee('Added')->assertSee('Download the rows with errors')->assertSee('Check the new patients for duplicates');

    $batch->refresh();
    expect($batch->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 4, 'skipped_count' => 2, 'failed_count' => 1])
        ->and(Patient::query()->where('legacy_code', 'OLD-1005')->sole()->gender)->toBe('female')
        ->and(Patient::query()->where('legacy_code', 'OLD-1001')->sole()->phone)->toBe('01991001001');
    $this->get(route('imports.errors', $batch))->assertOk()->assertDownload('list-errors.xlsx');

    // The fixed row goes in alone; the same file again adds nothing.
    $fixed = p13Upload('patients', "PATIENT ID,PATIENT NAME,MOBILE ,Sex,Age,Address\nOLD-1003,Sabina Yasmin,1991001003,F,35,Banani\n", 'fixed.csv');
    p13Check($fixed)->call('start');
    $again = p13Upload('patients', P13_PATIENTS);
    p13Check($again, ['gender' => ['fe' => 'female']], P13_SKIP_PLACEHOLDER)->call('start');

    expect($fixed->fresh()->created_count)->toBe(1)
        ->and($again->fresh()->created_count)->toBe(0)
        ->and(Patient::query()->where('legacy_code', 'like', 'OLD-10%')->count())->toBe(5);
});

it('13.12–13.13 accounts for every row, also for the owner, and finds possible duplicates', function () {
    $twin = Patient::query()->whereNotNull('phone')->whereNull('merged_into_id')->firstOrFail();
    $batch = p13Upload('patients', P13_PATIENTS."OLD-1006,{$twin->full_name},{$twin->phone},M,40,Mirpur\n");
    p13Check($batch, ['gender' => ['fe' => 'female']], P13_SKIP_PLACEHOLDER)->call('start');

    Volt::test('imports.show', ['batch' => $batch->fresh()])->call('reconcile')->assertSee('All 8 rows are accounted for.');
    $this->get(route('patients.duplicates', ['batch' => $batch->id]))->assertOk()->assertSee($twin->full_name);

    ($this->as)(RoleName::Owner);
    Volt::test('imports.show', ['batch' => $batch->fresh()])->call('reconcile')->assertSee('All 8 rows are accounted for.')->assertDontSee('Undo this import');
});

it('13.14 undoes an import with a reason, keeping patients who already came', function () {
    $batch = p13Upload('patients', P13_PATIENTS);
    p13Check($batch, ['gender' => ['fe' => 'female']], P13_SKIP_PLACEHOLDER)->call('start');
    $came = Patient::query()->where('legacy_code', 'OLD-1001')->sole();
    Invoice::query()->firstOrFail()->replicate(['invoice_no'])->forceFill(['patient_id' => $came->id, 'invoice_no' => 'P13-UNDO-1'])->saveQuietly();

    Volt::test('imports.show', ['batch' => $batch->fresh()])
        ->set('revertReason', 'no')->call('revert')->assertHasErrors('revertReason')
        ->set('revertReason', 'Wrong register uploaded')->call('revert')->assertHasNoErrors()
        ->assertSee('This import was undone')->assertSee('kept because it is in use');

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Reverted)
        ->and($came->fresh()->is_active)->toBeTrue()
        ->and(Patient::query()->where('legacy_code', 'OLD-1002')->sole()->is_active)->toBeFalse();
});

it('13.15 reads Bangla column names, Bangla digits and পুরুষ/মহিলা', function () {
    $batch = p13Upload('patients', "রোগীর নাম,মোবাইল,লিঙ্গ,বয়স\nশাহানা পারভীন,০১৯৯১০০২০০১,মহিলা,৩২\nকামরুল হাসান,০১৯৯১০০২০০২,পুরুষ,৪৫\n", 'বাংলা.csv');
    expect($batch->mapping)->toBe([0 => 'full_name', 1 => 'phone', 2 => 'gender', 3 => 'age_years']);

    p13Check($batch)->call('start');
    $p = Patient::query()->where('phone', '01991002001')->sole();
    expect($batch->fresh()->created_count)->toBe(2)
        ->and($p->full_name)->toBe('শাহানা পারভীন')->and($p->gender)->toBe('female')->and($p->age_years)->toBe(32)
        ->and(Patient::query()->where('phone', '01991002002')->sole()->gender)->toBe('male');
});

it('13.16 reads an Excel file with a title above the column names', function () {
    $path = tempnam(sys_get_temp_dir(), 'p13').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Green Dental — patient register 2023']));
    $writer->addRow(Row::fromValues([]));
    $writer->addRow(Row::fromValues(['Patient name', 'Mobile', 'Sex']));
    $writer->addRow(Row::fromValues(['Farzana Kabir', '01991003001', 'F']));
    $writer->close();

    Volt::test('imports.index')->call('start', 'patients')
        ->set('file', UploadedFile::fake()->createWithContent('register.xlsx', file_get_contents($path)))->call('upload')->assertHasNoErrors();
    $batch = ImportBatch::query()->latest('id')->firstOrFail();
    expect($batch->header_row)->toBe(3)->and($batch->mapping)->toBe([0 => 'full_name', 1 => 'phone', 2 => 'gender']);   // found under the title by itself

    // Changed by hand under File, it still works.
    Volt::test('imports.show', ['batch' => $batch])->assertSee('found on row 3')->call('go', 'file')->set('headerRow', 1)->call('saveFile')->assertHasNoErrors();
    expect($batch->fresh()->headers)->toBe(['Green Dental — patient register 2023']);
    Volt::test('imports.show', ['batch' => $batch->fresh()])->call('go', 'file')->set('headerRow', 3)->call('saveFile')->assertHasNoErrors()->assertSet('step', 'columns');
    p13Check($batch->fresh())->call('start');
    expect(Patient::query()->where('phone', '01991003001')->sole()->full_name)->toBe('Farzana Kabir');
    @unlink($path);
});

it('13.17 brings in old dues, income and expenses as the accountant; history stays out of receipts and vouchers', function () {
    ($this->as)(RoleName::Accountant);
    $patient = Patient::query()->whereNotNull('phone')->whereNull('merged_into_id')->firstOrFail();
    $doctor = Doctor::query()->with('staff')->firstOrFail();
    [$receipts, $vouchers] = [Receipt::query()->count(), PaymentVoucher::query()->count()];

    $dues = p13Upload('patient-dues', "Patient ID,Name,Previous due\n{$patient->patient_code},{$patient->full_name},1500\n");
    p13Check($dues)->call('start');
    expect($dues->fresh()->created_count)->toBe(1)
        ->and(Invoice::query()->where('patient_id', $patient->id)->where('kind', Invoice::KIND_OPENING_BALANCE)->exists())->toBeTrue();

    $daily = "DATE,DR. NAME,PATIENT NAME,EARNINGS,EXPENSES,AMOUNT\n"
        ."14-Jan-2023,{$doctor->staff->full_name},Tahmina Rashid,2000,Electricity bill,3500\n"
        ."20-Feb-2023,{$doctor->staff->full_name},Mizanur Karim,1200,,\n";
    $income = p13Upload('income-history', $daily, 'daily.csv');
    p13Check($income)->call('start');
    $expense = p13Upload('expense-history', $daily, 'daily.csv');
    p13Check($expense, ['expense_category_id' => ['electricity bill' => ValueParser::CREATE]])->call('start');

    expect($income->fresh()->created_count)->toBe(2)->and($expense->fresh()->created_count)->toBe(1)
        ->and(LegacyTransaction::query()->where('direction', 'income')->whereYear('occurred_on', 2023)->where('doctor_id', $doctor->id)->sum('amount'))->toEqual(3200)
        ->and([Receipt::query()->count(), PaymentVoucher::query()->count()])->toBe([$receipts, $vouchers]);

    Volt::test('imports.show', ['batch' => $income->fresh()])->call('reconcile')->assertSee('All 2 rows are accounted for.')->assertSee('৳3,200');
    $this->get(route('reports.history', ['from' => '2023-01-01', 'to' => '2023-12-31']))->assertOk()->assertSee('Jan 2023')->assertSee('Electricity bill');
});

it('13 (stock) lets the inventory staff bring in the stock list', function () {
    ($this->as)(RoleName::InventoryStaff);

    $batch = p13Upload('stock-items', "Item,Unit,Qty,Unit cost,Reorder level\nComposite A2 syringe,syringe,14,950,5\nProphy paste cup,cup,200,12,50\n");
    p13Check($batch)->call('start');

    expect($batch->fresh()->created_count)->toBe(2)
        ->and((float) InventoryItem::query()->where('name', 'Composite A2 syringe')->sole()->qty_on_hand)->toBe(14.0);
});
