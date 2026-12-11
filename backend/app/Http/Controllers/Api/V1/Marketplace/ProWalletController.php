<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Http\Controllers\Controller;
use App\Models\CommissionPayment;
use App\Models\ProLedgerEntry;
use App\Models\TechnicianProfile;
use App\Services\Wallet\ProWallet;
use App\Services\Wallet\WalletSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The professional's Wallet: what they owe PakFix in commission, every job's
 * share, where to pay, and the payments they reported.
 */
class ProWalletController extends Controller
{
    public function __construct(private readonly ProWallet $wallet)
    {
    }

    /** `GET /pro/wallet` — the balance, where to pay, recent lines and payments. */
    public function show(Request $request): JsonResponse
    {
        $profile = $this->profile($request);

        $entries = ProLedgerEntry::where('technician_profile_id', $profile->id)
            ->with('booking.category')
            ->latest('id')
            ->limit(50)
            ->get();
        $payments = CommissionPayment::where('technician_profile_id', $profile->id)
            ->latest('id')
            ->limit(20)
            ->get();

        return ApiResponse::success([
            ...$this->wallet->present($profile),
            'entries' => $entries->map(fn (ProLedgerEntry $e) => ProWallet::presentEntry($e))->all(),
            'payments' => $payments->map(fn (CommissionPayment $p) => ProWallet::presentPayment($p))->all(),
        ]);
    }

    /**
     * `POST /pro/wallet/payments` — multipart `amount_minor`, `transaction_id`
     * and `screenshot` (a photo of the JazzCash receipt).
     */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:100', 'max:100000000'],
            'transaction_id' => ['required', 'string', 'min:6', 'max:40', 'regex:/^[A-Za-z0-9\-]+$/'],
            'screenshot' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('pakfix.uploads.max_image_kb', 8192)],
        ], [
            'amount_minor.required' => 'Enter the amount you paid.',
            'amount_minor.min' => 'Enter the amount you paid.',
            'transaction_id.required' => 'Enter the transaction ID from your JazzCash receipt.',
            'transaction_id.min' => 'Enter the full transaction ID from your JazzCash receipt.',
            'transaction_id.regex' => 'The transaction ID has only letters and numbers.',
            'screenshot.required' => 'Add a screenshot of the payment.',
            'screenshot.mimes' => 'The screenshot must be a photo (JPG, PNG or WebP).',
            'screenshot.max' => 'That screenshot is too large. It must be under 8 MB.',
        ]);

        $profile = $this->profile($request);
        $payment = $this->wallet->submit($profile, (int) $data['amount_minor'], $data['transaction_id'], $request->file('screenshot'));

        return ApiResponse::created(ProWallet::presentPayment($payment), 'Payment sent for checking. PakFix will confirm it soon.');
    }

    /** `GET /wallet/qr` — PakFix's JazzCash payment QR (public: it is printed on posters too). */
    public function qr(WalletSettings $settings): StreamedResponse|BinaryFileResponse
    {
        $source = $settings->qrSource();
        $headers = ['Cache-Control' => 'public, max-age=300'];

        return isset($source['file'])
            ? response()->file($source['file'], $headers)
            : Storage::disk($source['disk'])->response($source['path'], null, $headers);
    }

    private function profile(Request $request): TechnicianProfile
    {
        return $request->user()->technicianProfile
            ?? abort(403, 'This account is not a professional account.');
    }
}
