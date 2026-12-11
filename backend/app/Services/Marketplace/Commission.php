<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Services\Wallet\WalletSettings;

/**
 * PakFix's commission on a job total: the percentage set in Admin › Wallet
 * (0 makes PakFix free). The professional owes it once the job is confirmed.
 */
final class Commission
{
    public static function on(int $totalMinor): int
    {
        return (int) round($totalMinor * app(WalletSettings::class)->percent() / 100);
    }
}
