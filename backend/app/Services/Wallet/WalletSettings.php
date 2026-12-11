<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * The commission rate, the limit, and where professionals pay: changed by
 * PakFix in Admin › Wallet, never in code. Read on every job, so cached.
 */
class WalletSettings
{
    private const CACHE_KEY = 'wallet:settings';

    /** The QR printed by JazzCash, shipped with the app until one is uploaded. */
    public const DEFAULT_QR = 'wallet/jazzcash-qr.jpg';

    /** @return array{commission_percent: float, block_limit_minor: int, account_title: string, account_number: string, till_id: string, qr_path: string|null} */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $values = Setting::where('group', 'wallet')->pluck('value', 'key');

            return [
                'commission_percent' => max(0.0, min(100.0, (float) ($values['wallet.commission_percent'] ?? 25))),
                'block_limit_minor' => max(0, (int) round((float) ($values['wallet.block_limit'] ?? 1000) * 100)),
                'account_title' => (string) ($values['wallet.account_title'] ?? ''),
                'account_number' => (string) ($values['wallet.account_number'] ?? ''),
                'till_id' => (string) ($values['wallet.till_id'] ?? ''),
                'qr_path' => $values['wallet.qr_path'] ?? null,
            ];
        });
    }

    public function percent(): float
    {
        return $this->all()['commission_percent'];
    }

    /** 0 means never block. */
    public function blockLimitMinor(): int
    {
        return $this->all()['block_limit_minor'];
    }

    /** Where the QR image is served (any signed-in professional can see it). */
    public function qrUrl(): string
    {
        $version = substr(md5((string) ($this->all()['qr_path'] ?? 'default')), 0, 8);

        return url('/api/v1/wallet/qr').'?v='.$version;
    }

    /** @return array{disk: string, path: string}|array{file: string} */
    public function qrSource(): array
    {
        $path = $this->all()['qr_path'];
        if ($path && Storage::disk('local')->exists($path)) {
            return ['disk' => 'local', 'path' => $path];
        }

        return ['file' => resource_path(self::DEFAULT_QR)];
    }

    /** @param array<string, string|null> $values keys without the "wallet." prefix */
    public function update(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::where('key', 'wallet.'.$key)->update(['value' => $value, 'updated_at' => now()]);
        }
        Cache::forget(self::CACHE_KEY);
    }
}
