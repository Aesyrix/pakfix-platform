<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a professional's commission account. Positive amounts are
 * owed to PakFix (a job's commission), negative ones paid or taken off
 * (an approved payment, a refunded job). The balance is their sum.
 */
class ProLedgerEntry extends Model
{
    use HasUuid;

    public const COMMISSION = 'commission';

    public const PAYMENT = 'payment';

    public const REVERSAL = 'reversal';

    public const ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'technician_profile_id', 'booking_id', 'commission_payment_id', 'type', 'amount_minor',
        'rate', 'job_total_minor', 'note', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'job_total_minor' => 'integer',
            'rate' => 'float',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(CommissionPayment::class, 'commission_payment_id');
    }
}
