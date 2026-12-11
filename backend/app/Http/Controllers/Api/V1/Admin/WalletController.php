<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommissionPayment;
use App\Models\ProLedgerEntry;
use App\Models\TechnicianProfile;
use App\Services\Audit\AuditLogger;
use App\Services\Wallet\ProWallet;
use App\Services\Wallet\WalletSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin › Wallet: check the commission payments professionals report against
 * the JazzCash statement, see who owes what, and change the rate, the limit
 * and the payment details (including the QR).
 */
class WalletController extends Controller
{
    public function __construct(
        private readonly ProWallet $wallet,
        private readonly WalletSettings $settings,
    ) {
    }

    /** `GET /admin/wallet/payments?status=pending|approved|rejected` */
    public function payments(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), [CommissionPayment::PENDING, CommissionPayment::APPROVED, CommissionPayment::REJECTED], true)
            ? $request->query('status')
            : CommissionPayment::PENDING;

        $payments = CommissionPayment::where('status', $status)
            ->with(['technicianProfile.user', 'reviewer'])
            ->orderBy($status === CommissionPayment::PENDING ? 'id' : 'reviewed_at', $status === CommissionPayment::PENDING ? 'asc' : 'desc')
            ->limit(100)
            ->get();

        return ApiResponse::success([
            'payments' => $payments->map(fn (CommissionPayment $p) => [
                ...ProWallet::presentPayment($p),
                'pro' => $this->proSummary($p->technicianProfile),
                'reviewed_by' => $p->reviewer?->name,
                // Same-origin path, like verification documents: the admin site and the API share a domain.
                'screenshot_url' => "/api/v1/admin/wallet/payments/{$p->uuid}/screenshot",
            ])->all(),
            'counts' => CommissionPayment::select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /** `GET /admin/wallet/payments/{uuid}/screenshot` — private; never cached. */
    public function screenshot(string $uuid): StreamedResponse
    {
        $payment = CommissionPayment::where('uuid', $uuid)->firstOrFail();
        abort_unless(Storage::disk($payment->screenshot_disk)->exists($payment->screenshot_path), 404, 'That file is missing.');

        return Storage::disk($payment->screenshot_disk)->response($payment->screenshot_path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** `POST /admin/wallet/payments/{uuid}/approve` — optional `received_minor` when the amount received differs. */
    public function approve(Request $request, string $uuid, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['received_minor' => ['nullable', 'integer', 'min:100', 'max:100000000']]);
        $payment = CommissionPayment::where('uuid', $uuid)->firstOrFail();
        $payment = $this->wallet->approve($payment, $request->user(), isset($data['received_minor']) ? (int) $data['received_minor'] : null);
        $audit->record('wallet.payment.approved', $payment, [], ['amount_minor' => $payment->amount_minor], 'Commission payment approved.', $request->user());

        return ApiResponse::success(ProWallet::presentPayment($payment), 'Payment approved. It now counts in the professional\'s Wallet.');
    }

    /** `POST /admin/wallet/payments/{uuid}/reject` — `reason`, shown to the professional. */
    public function reject(Request $request, string $uuid, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], [
            'reason.required' => 'Write why, for example "Not found in the JazzCash statement". The professional sees it.',
        ]);
        $payment = CommissionPayment::where('uuid', $uuid)->firstOrFail();
        $payment = $this->wallet->reject($payment, $request->user(), $data['reason']);
        $audit->record('wallet.payment.rejected', $payment, [], ['reason' => $data['reason']], 'Commission payment rejected.', $request->user());

        return ApiResponse::success(ProWallet::presentPayment($payment), 'Payment rejected. The professional has been told why.');
    }

    /** `GET /admin/wallet/balances` — professionals who owe commission, most first. */
    public function balances(): JsonResponse
    {
        $rows = ProLedgerEntry::select('technician_profile_id', DB::raw('sum(amount_minor) as owed'))
            ->groupBy('technician_profile_id')
            ->having('owed', '>', 0)
            ->orderByDesc('owed')
            ->limit(200)
            ->get();
        $profiles = TechnicianProfile::with('user')->whereIn('id', $rows->pluck('technician_profile_id'))->get()->keyBy('id');
        $limit = $this->settings->blockLimitMinor();

        return ApiResponse::success($rows->map(fn ($r) => [
            'pro' => $this->proSummary($profiles[$r->technician_profile_id] ?? null),
            'owed' => ['minor' => (int) $r->owed, 'display' => 'Rs '.number_format(((int) $r->owed) / 100)],
            'blocked' => $limit > 0 && (int) $r->owed >= $limit,
        ])->all());
    }

    /** `GET /admin/wallet/settings` */
    public function settings(): JsonResponse
    {
        $s = $this->settings->all();

        return ApiResponse::success([
            'commission_percent' => $s['commission_percent'],
            'block_limit' => (int) round($s['block_limit_minor'] / 100),
            'account_title' => $s['account_title'],
            'account_number' => $s['account_number'],
            'till_id' => $s['till_id'],
            'qr_url' => $this->settings->qrUrl(),
        ]);
    }

    /** `PATCH /admin/wallet/settings` */
    public function updateSettings(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'commission_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'block_limit' => ['required', 'integer', 'min:0', 'max:1000000'],
            'account_title' => ['required', 'string', 'min:2', 'max:80'],
            'account_number' => ['required', 'string', 'regex:/^[0-9 \-]{8,24}$/'],
            'till_id' => ['nullable', 'string', 'regex:/^[0-9 ]{4,20}$/'],
        ], [
            'account_number.regex' => 'Enter the account number in digits.',
            'till_id.regex' => 'Enter the till ID in digits.',
        ]);
        $this->settings->update([
            'commission_percent' => (string) $data['commission_percent'],
            'block_limit' => (string) $data['block_limit'],
            'account_title' => trim($data['account_title']),
            'account_number' => trim($data['account_number']),
            'till_id' => trim((string) ($data['till_id'] ?? '')),
        ]);
        $audit->record('wallet.settings.updated', null, [], $data, 'Wallet settings changed.', $request->user());

        return $this->settings();
    }

    /** `POST /admin/wallet/settings/qr` — multipart `qr`: the new payment QR image. */
    public function uploadQr(Request $request, AuditLogger $audit): JsonResponse
    {
        $request->validate([
            'qr' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], ['qr.mimes' => 'Upload the QR as a photo (JPG, PNG or WebP).']);

        $old = $this->settings->all()['qr_path'];
        $path = $request->file('qr')->storeAs('wallet', 'qr-'.Str::random(12).'.'.$request->file('qr')->guessExtension(), 'local');
        $this->settings->update(['qr_path' => $path]);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }
        $audit->record('wallet.qr.updated', null, [], ['path' => $path], 'Payment QR changed.', $request->user());

        return $this->settings();
    }

    /** @return array<string, mixed>|null */
    private function proSummary(?TechnicianProfile $p): ?array
    {
        if ($p === null) {
            return null;
        }

        return [
            'id' => $p->uuid,
            'name' => $p->displayName(),
            'phone' => $p->user?->phone,
            'user_id' => $p->user?->uuid,
            'payment_code' => $this->wallet->paymentCode($p),
            'owed' => ['minor' => max(0, $this->wallet->balance($p)), 'display' => 'Rs '.number_format(max(0, $this->wallet->balance($p)) / 100)],
        ];
    }
}
