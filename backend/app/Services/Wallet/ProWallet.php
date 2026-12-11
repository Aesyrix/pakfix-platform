<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Booking;
use App\Models\CommissionPayment;
use App\Models\ProLedgerEntry;
use App\Models\TechnicianProfile;
use App\Models\User;
use App\Services\Notifications\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A professional's commission account.
 *
 *  - Every confirmed job adds PakFix's commission (the set percentage of the
 *    job total) to what the professional owes; a job later refunded takes it
 *    off again.
 *  - Once what they owe reaches the limit, they get no new jobs, alerts or
 *    offers until they pay. Jobs already booked carry on.
 *  - They pay to PakFix's JazzCash account and report it with the amount,
 *    the transaction ID and a screenshot. It counts only once PakFix has
 *    checked it against the JazzCash statement and approved it.
 */
class ProWallet
{
    public function __construct(private readonly WalletSettings $settings)
    {
    }

    /** Adds a confirmed job's commission. Safe to call twice: one charge per job. */
    public function charge(Booking $booking): ?ProLedgerEntry
    {
        if (! $booking->technician_profile_id || (int) $booking->total_minor <= 0) {
            return null;
        }
        $rate = $this->settings->percent();
        $amount = (int) round((int) $booking->total_minor * $rate / 100);
        if ($amount <= 0) {
            return null;
        }

        $entry = ProLedgerEntry::firstOrCreate(
            ['booking_id' => $booking->id, 'type' => ProLedgerEntry::COMMISSION],
            [
                'technician_profile_id' => $booking->technician_profile_id,
                'amount_minor' => $amount,
                'rate' => $rate,
                'job_total_minor' => (int) $booking->total_minor,
                'note' => $booking->reference,
            ],
        );

        if ($entry->wasRecentlyCreated) {
            $profile = TechnicianProfile::find($booking->technician_profile_id);
            if ($profile && $this->isBlocked($profile)) {
                app(Notifier::class)->commissionLimitReached($profile, $this->balance($profile));
            }
        }

        return $entry;
    }

    /** A refunded job: its commission comes off again (once). */
    public function reverse(Booking $booking): void
    {
        $charge = ProLedgerEntry::where('booking_id', $booking->id)->where('type', ProLedgerEntry::COMMISSION)->first();
        if ($charge === null) {
            return;
        }

        ProLedgerEntry::firstOrCreate(
            ['booking_id' => $booking->id, 'type' => ProLedgerEntry::REVERSAL],
            [
                'technician_profile_id' => $charge->technician_profile_id,
                'amount_minor' => -$charge->amount_minor,
                'note' => $booking->reference,
            ],
        );
    }

    /** What the professional owes PakFix now (never below zero on screen). */
    public function balance(TechnicianProfile $profile): int
    {
        return (int) ProLedgerEntry::where('technician_profile_id', $profile->id)->sum('amount_minor');
    }

    public function isBlocked(TechnicianProfile $profile): bool
    {
        $limit = $this->settings->blockLimitMinor();

        return $limit > 0 && $this->balance($profile) >= $limit;
    }

    /** The message a blocked professional sees wherever new jobs would be. */
    public function blockedMessage(TechnicianProfile $profile): string
    {
        return 'You owe PakFix Rs '.number_format($this->balance($profile) / 100).' in commission. Pay it in Wallet to receive new jobs again.';
    }

    /** The ID a professional writes in the JazzCash note, e.g. PFP-000012. Made once. */
    public function paymentCode(TechnicianProfile $profile): string
    {
        if ($profile->payment_code) {
            return $profile->payment_code;
        }
        $code = 'PFP-'.str_pad((string) $profile->id, 6, '0', STR_PAD_LEFT);
        $profile->forceFill(['payment_code' => $code])->save();

        return $code;
    }

    /** A professional reports a payment. Counts once PakFix approves it. */
    public function submit(TechnicianProfile $profile, int $amountMinor, string $transactionId, UploadedFile $screenshot): CommissionPayment
    {
        $transactionId = strtoupper(trim($transactionId));
        $used = CommissionPayment::where('transaction_id', $transactionId)
            ->where('status', '!=', CommissionPayment::REJECTED)
            ->exists();
        if ($used) {
            throw ValidationException::withMessages(['transaction_id' => 'This transaction ID has already been reported.']);
        }
        if (CommissionPayment::where('technician_profile_id', $profile->id)->where('status', CommissionPayment::PENDING)->count() >= 3) {
            throw ValidationException::withMessages(['payment' => 'You have 3 payments waiting to be checked. Please wait until PakFix checks them.']);
        }
        // No prepaying: a payment is only reported against commission owed
        // and not already covered by payments waiting to be checked.
        $waiting = (int) CommissionPayment::where('technician_profile_id', $profile->id)
            ->where('status', CommissionPayment::PENDING)
            ->sum('amount_minor');
        if ($this->balance($profile) - $waiting <= 0) {
            throw ValidationException::withMessages(['payment' => 'You don\'t owe PakFix anything right now.']);
        }

        $path = $screenshot->storeAs(
            'commission-payments/'.$profile->id,
            Str::uuid()->toString().'.'.($screenshot->guessExtension() ?: 'jpg'),
            'local',
        );

        $payment = CommissionPayment::create([
            'technician_profile_id' => $profile->id,
            'amount_minor' => $amountMinor,
            'transaction_id' => $transactionId,
            'screenshot_disk' => 'local',
            'screenshot_path' => $path,
            'status' => CommissionPayment::PENDING,
        ]);
        $this->paymentCode($profile);

        return $payment;
    }

    /**
     * PakFix found the payment in the JazzCash statement. The amount received
     * may differ from the one reported; PakFix records what arrived.
     */
    public function approve(CommissionPayment $payment, User $admin, ?int $receivedMinor = null): CommissionPayment
    {
        $payment = DB::transaction(function () use ($payment, $admin, $receivedMinor): CommissionPayment {
            $payment = CommissionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== CommissionPayment::PENDING) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been checked.']);
            }
            $amount = $receivedMinor ?? $payment->amount_minor;
            $payment->forceFill([
                'status' => CommissionPayment::APPROVED,
                'amount_minor' => $amount,
                'reviewed_by_user_id' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            ProLedgerEntry::create([
                'technician_profile_id' => $payment->technician_profile_id,
                'commission_payment_id' => $payment->id,
                'type' => ProLedgerEntry::PAYMENT,
                'amount_minor' => -$amount,
                'note' => $payment->transaction_id,
                'created_by_user_id' => $admin->id,
            ]);

            return $payment;
        });

        app(Notifier::class)->commissionPaymentChecked($payment);

        return $payment;
    }

    public function reject(CommissionPayment $payment, User $admin, string $reason): CommissionPayment
    {
        if ($payment->status !== CommissionPayment::PENDING) {
            throw ValidationException::withMessages(['payment' => 'This payment has already been checked.']);
        }
        $payment->forceFill([
            'status' => CommissionPayment::REJECTED,
            'rejection_reason' => $reason,
            'reviewed_by_user_id' => $admin->id,
            'reviewed_at' => now(),
        ])->save();

        app(Notifier::class)->commissionPaymentChecked($payment);

        return $payment;
    }

    /**
     * Everything the Wallet screen shows.
     *
     * @return array<string, mixed>
     */
    public function present(TechnicianProfile $profile): array
    {
        $s = $this->settings->all();
        $balance = $this->balance($profile);
        $money = fn (int $minor) => ['minor' => $minor, 'display' => 'Rs '.number_format($minor / 100)];
        $pending = CommissionPayment::where('technician_profile_id', $profile->id)
            ->where('status', CommissionPayment::PENDING)
            ->sum('amount_minor');

        return [
            'owed' => $money(max(0, $balance)),
            // Paid ahead of new jobs (rare): shown as credit.
            'credit' => $money(max(0, -$balance)),
            'waiting_check' => $money((int) $pending),
            'limit' => $money($s['block_limit_minor']),
            'commission_percent' => $s['commission_percent'],
            'blocked' => $this->isBlocked($profile),
            'blocked_message' => $this->isBlocked($profile) ? $this->blockedMessage($profile) : null,
            'payment_code' => $this->paymentCode($profile),
            'pay_to' => [
                'account_title' => $s['account_title'],
                'account_number' => $s['account_number'],
                'till_id' => $s['till_id'],
                'qr_url' => $this->settings->qrUrl(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function presentEntry(ProLedgerEntry $e): array
    {
        return [
            'id' => $e->uuid,
            'type' => $e->type,
            'amount' => ['minor' => $e->amount_minor, 'display' => 'Rs '.number_format(abs($e->amount_minor) / 100)],
            'rate' => $e->rate,
            'job_total' => $e->job_total_minor === null ? null : ['minor' => $e->job_total_minor, 'display' => 'Rs '.number_format($e->job_total_minor / 100)],
            'booking' => $e->relationLoaded('booking') && $e->booking ? [
                'id' => $e->booking->uuid,
                'reference' => $e->booking->reference,
                'category' => $e->booking->relationLoaded('category') ? $e->booking->category?->name : null,
            ] : null,
            'note' => $e->note,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentPayment(CommissionPayment $p): array
    {
        return [
            'id' => $p->uuid,
            'reference' => $p->reference,
            'amount' => ['minor' => $p->amount_minor, 'display' => 'Rs '.number_format($p->amount_minor / 100)],
            'transaction_id' => $p->transaction_id,
            'status' => $p->status,
            'rejection_reason' => $p->rejection_reason,
            'created_at' => $p->created_at?->toIso8601String(),
            'reviewed_at' => $p->reviewed_at?->toIso8601String(),
        ];
    }
}
