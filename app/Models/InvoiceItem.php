<?php

namespace App\Models;

use App\Enums\InvoiceItemStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a bill. doctor_id says who earns it (M10 settlements).
 *
 * @property int $id
 * @property int $invoice_id
 * @property int|null $procedure_id
 * @property int|null $treatment_id
 * @property int|null $doctor_id
 * @property string $description
 * @property string|null $tooth_number
 * @property int $qty
 * @property string $unit_price
 * @property string $discount_amount
 * @property string|null $discount_reason
 * @property int|null $discount_approved_by
 * @property string $line_total
 * @property InvoiceItemStatus $status
 * @property int $sort_order
 * @property-read Invoice $invoice
 * @property-read Procedure|null $procedure
 * @property-read Treatment|null $treatment
 * @property-read Doctor|null $doctor
 */
class InvoiceItem extends Model
{
    /** @use HasFactory<InvoiceItemFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = [
        'invoice_id', 'procedure_id', 'treatment_id', 'doctor_id', 'description', 'tooth_number',
        'qty', 'unit_price', 'discount_amount', 'discount_reason', 'line_total', 'sort_order',
    ];

    protected $attributes = ['status' => 'active', 'qty' => 1, 'discount_amount' => '0.00', 'sort_order' => 0];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'status' => InvoiceItemStatus::class,
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Procedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    /** @return BelongsTo<Treatment, $this> */
    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
