<?php

namespace App\Actions\Expenses;

use App\Actions\Billing\Refunds;
use App\Actions\Lab\LabBills;
use App\Actions\Settlements\SettlementWorkflow;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\SequenceSeries;
use App\Models\ExpenseCategory;
use App\Models\PatientFile;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\Refund;
use App\Models\Settlement;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Audit;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;

/**
 * Payment vouchers (M08). A voucher is numbered when it is written (PV-YYYY-NNNNNN by its
 * date's year) and starts as a draft; voided numbers stay used. Paid to a payee from the
 * list, or to a name typed for a one-off. Every method except cash needs its reference.
 * Dates of closed days are refused (M09).
 *
 * Other modules (refund M07-13, settlement M10, lab M11, purchase M12) create their draft
 * vouchers through create() with their record as the source; their own permission check
 * applies then, not expenses.create.
 */
class PaymentVouchers
{
    public function __construct(private NumberSequenceService $numbers) {}

    /**
     * @param  array<string, mixed>  $input  voucher_date?, payee_id? | payee_name, expense_category_id, amount, method, reference?, description, legacy_voucher_no?
     */
    public function create(array $input, ?Model $source = null, ?UploadedFile $bill = null): PaymentVoucher
    {
        if ($source === null) {
            $this->authorize('expenses.create');
        }
        $data = $this->validate($input, referenceLater: $source !== null);
        $date = Carbon::parse($data['voucher_date'] ?? today());
        ClosedPeriodGuard::assertOpen($date, 'voucher_date');

        return DB::transaction(function () use ($data, $date, $source, $bill) {
            $voucher = new PaymentVoucher([...$data, 'voucher_date' => $date->toDateString()]);
            $voucher->voucher_no = $this->numbers->next(SequenceSeries::PaymentVoucher, $date);
            if ($source !== null) {
                $voucher->source()->associate($source);
            }
            $voucher->save();
            if ($bill !== null) {
                $this->attachBill($voucher, $bill);
            }

            return $voucher;
        });
    }

    public function attachBill(PaymentVoucher $voucher, UploadedFile $bill): void
    {
        $v = Validator::make(['bill' => $bill], ['bill' => ['file', 'mimetypes:'.implode(',', PatientFile::MIMES), 'max:10240']], [
            'bill.mimetypes' => __('Upload a JPG, PNG or WebP image, or a PDF.'),
            'bill.max' => __('The file is larger than 10 MB.'),
        ]);
        $v->validate();
        try {
            $voucher->addMedia($bill)->usingFileName('bill-'.$voucher->voucher_no.'.'.strtolower($bill->guessExtension() ?? 'bin'))->toMediaCollection('bill');
        } catch (FileUnacceptableForCollection) {
            throw ValidationException::withMessages(['bill' => __('Upload a JPG, PNG or WebP image, or a PDF.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $referenceLater  a draft written by another module (e.g. a bKash refund) gets its TrxID before it is paid
     * @return array<string, mixed>
     */
    public function validate(array $input, bool $referenceLater = false): array
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $raw = $input['amount'] ?? null;
        $input['amount'] = $raw === null ? null : (Money::normalize((string) $raw) ?? 'invalid');
        $input['payee_id'] = empty($input['payee_id']) ? null : (int) $input['payee_id'];

        $validator = Validator::make($input, [
            'voucher_date' => ['nullable', 'date', 'before_or_equal:today'],
            'payee_id' => ['nullable', 'integer', Rule::exists('payees', 'id')->where('is_active', true)],
            'payee_name' => ['nullable', 'string', 'max:150', Rule::requiredIf($input['payee_id'] === null)],
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('is_active', true)],
            'amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:500'],
            'legacy_voucher_no' => ['nullable', 'string', 'max:30'],
        ], [
            'payee_name.required' => __('Choose a payee or type who was paid.'),
            'expense_category_id.required' => __('Choose what the money was spent on.'),
            'expense_category_id.exists' => __('Choose a category that is in use.'),
            'amount.*' => __('Enter the amount paid in taka, e.g. 1500.'),
            'description.required' => __('Say what it was for, e.g. "November electricity bill".'),
        ]);
        $validator->after(function ($v) use ($input, $referenceLater) {
            $method = PaymentMethod::tryFrom((string) ($input['method'] ?? ''));
            if (! $referenceLater && $method?->needsReference() && empty($input['reference'])) {
                $v->errors()->add('reference', __(':method needs its transaction reference.', ['method' => $method->label()]));
            }
        });
        $data = $validator->validate();

        if ($data['payee_id'] !== null) {
            $data['payee_name'] = Payee::findOrFail($data['payee_id'])->name; // the name as it was when paid
        }
        ExpenseCategory::findOrFail($data['expense_category_id']);

        return $data;
    }

    /**
     * Change a draft. By whoever wrote it (expenses.create) or an accountant
     * (expenses.update). Approved and paid vouchers are only voided.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(PaymentVoucher $voucher, array $input, ?UploadedFile $bill = null): PaymentVoucher
    {
        $user = $this->user();
        if (! $user->can('expenses.update') && ! ($user->can('expenses.create') && $voucher->created_by === $user->id)) {
            throw new AuthorizationException(__('Only whoever wrote this voucher, or an accountant, can change it.'));
        }
        $data = $this->validate($input);
        $date = Carbon::parse($data['voucher_date'] ?? $voucher->voucher_date);
        ClosedPeriodGuard::assertOpen($date, 'voucher_date');

        return DB::transaction(function () use ($voucher, $data, $date, $bill) {
            $voucher = $this->locked($voucher, PaymentVoucherStatus::Draft, __('Only a draft can be changed; void it instead.'));
            $voucher->fill([...$data, 'voucher_date' => $date->toDateString()])->save();
            if ($bill !== null) {
                $this->attachBill($voucher, $bill);
            }

            return $voucher;
        });
    }

    /** A manager approves the draft (expenses.approve). */
    public function approve(PaymentVoucher $voucher): PaymentVoucher
    {
        $this->authorize('expenses.approve');

        return DB::transaction(function () use ($voucher) {
            $voucher = $this->locked($voucher, PaymentVoucherStatus::Draft, __('Only a draft can be approved.'));
            $voucher->forceFill(['status' => PaymentVoucherStatus::Approved, 'approved_at' => now(), 'approved_by' => auth()->id()])->save();
            Audit::record('approved', $voucher, "Voucher {$voucher->voucher_no} approved: ".Money::format($voucher->amount));

            return $voucher;
        });
    }

    /**
     * The money was handed over (manager or accountant). The voucher takes the day it was
     * paid as its date — that is the day the cash left (daily closing, M08-06).
     */
    public function pay(PaymentVoucher $voucher, ?string $on = null): PaymentVoucher
    {
        $user = $this->user();
        if (! $user->canAny(['expenses.approve', 'expenses.update'])) {
            throw new AuthorizationException;
        }
        $date = Carbon::parse($on ?: today());
        if ($date->isFuture()) {
            throw ValidationException::withMessages(['paid_on' => __('The payment date cannot be in the future.')]);
        }
        ClosedPeriodGuard::assertOpen($date, 'paid_on');

        return DB::transaction(function () use ($voucher, $date) {
            $voucher = $this->locked($voucher, PaymentVoucherStatus::Approved, __('Only an approved voucher can be paid.'));
            if ($voucher->method->needsReference() && blank($voucher->reference)) {
                throw ValidationException::withMessages(['status' => __(':method needs its transaction reference — add it to the voucher before marking it paid.', ['method' => $voucher->method->label()])]);
            }
            $voucher->forceFill(['status' => PaymentVoucherStatus::Paid, 'paid_at' => now(), 'paid_by' => auth()->id(), 'voucher_date' => $date->toDateString()])->save();
            Audit::record('paid', $voucher, "Voucher {$voucher->voucher_no} paid: ".Money::format($voucher->amount).' by '.$voucher->method->label());
            if ($voucher->source instanceof Refund) {
                app(Refunds::class)->voucherPaid($voucher->source);
            }
            if ($voucher->source instanceof Settlement) {
                app(SettlementWorkflow::class)->voucherPaid($voucher->source, $voucher); // the doctor is paid (M10-05)
            }
            app(LabBills::class)->voucherChanged($voucher); // lab orders it pays (M11-04)

            return $voucher;
        });
    }

    /** Void with a reason (expenses.void). A paid one only while its day is still open. */
    public function void(PaymentVoucher $voucher, ?string $reason): PaymentVoucher
    {
        $this->authorize('expenses.void');
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['void_reason' => __('Give a reason.')]);
        }

        return DB::transaction(function () use ($voucher, $reason) {
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucher->id);
            if ($voucher->status === PaymentVoucherStatus::Void) {
                throw ValidationException::withMessages(['void_reason' => __('This voucher is already void.')]);
            }
            if ($voucher->status === PaymentVoucherStatus::Paid) {
                ClosedPeriodGuard::assertOpen($voucher->voucher_date, 'void_reason');
            }
            $was = $voucher->status;
            $voucher->forceFill(['status' => PaymentVoucherStatus::Void, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('voided', $voucher, "Voucher {$voucher->voucher_no} voided (was {$was->value})", reason: $reason);
            if ($voucher->source instanceof Refund) {
                app(Refunds::class)->voucherVoided($voucher->source, $reason); // the money is the patient's credit again
            }
            if ($voucher->source instanceof Settlement) {
                app(SettlementWorkflow::class)->voucherVoided($voucher->source, $voucher); // the statement is unpaid again
            }
            app(LabBills::class)->voucherChanged($voucher);

            return $voucher;
        });
    }

    private function locked(PaymentVoucher $voucher, PaymentVoucherStatus $expected, string $message): PaymentVoucher
    {
        $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucher->id);
        if ($voucher->status !== $expected) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $voucher;
    }

    private function user(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }

    private function authorize(string $permission): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can($permission)) {
            throw new AuthorizationException;
        }
    }
}
