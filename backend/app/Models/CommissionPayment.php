<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasReference;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A professional's report that they paid commission to PakFix: the amount,
 * the JazzCash transaction ID and a screenshot. PakFix checks it against
 * the JazzCash statement before it counts (status approved).
 */
class CommissionPayment extends Model
{
    use HasReference;
    use HasUuid;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected string $referencePrefix = 'PFC';

    protected $fillable = [
        'technician_profile_id', 'amount_minor', 'transaction_id', 'screenshot_disk', 'screenshot_path',
        'status', 'reviewed_by_user_id', 'reviewed_at', 'rejection_reason',
    ];

    // The file's location is never sent; reviewers fetch it through an admin route.
    protected $hidden = ['screenshot_disk', 'screenshot_path'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function technicianProfile(): BelongsTo
    {
        return $this->belongsTo(TechnicianProfile::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
