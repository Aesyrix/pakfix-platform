<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\QuoteRequest;
use App\Models\TechnicianProfile;
use App\Services\Wallet\ProWallet;
use Illuminate\Support\Collection;

/**
 * Decides which open requests a professional may see and bid on.
 *
 * A request is in reach when the professional offers its category (or the
 * category's parent, so an "AC / HVAC" pro sees "AC Gas Refilling"), or it is
 * a custom request ("Something else") and they take custom requests; and its
 * location is within the professional's service radius. The database narrows
 * by a bounding box first; the exact great-circle distance is checked in PHP,
 * which keeps the query portable across SQLite, MySQL and PostgreSQL.
 */
class RequestMatcher
{
    private const KM_PER_DEGREE_LAT = 111.32;

    public function radiusFor(TechnicianProfile $profile): int
    {
        $radius = (int) ($profile->service_radius_km ?: config('pakfix.marketplace.default_radius_km', 20));

        return min($radius, (int) config('pakfix.matching.max_radius_km', 50));
    }

    /** @return list<int> Category ids this professional can be matched on. */
    public function categoryIdsFor(TechnicianProfile $profile): array
    {
        return $profile->services()
            ->where('is_active', true)
            ->pluck('service_category_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Open requests in reach, nearest first, each with `distance_km` set.
     *
     * @return Collection<int, QuoteRequest>
     */
    public function nearby(TechnicianProfile $profile, int $limit = 50): Collection
    {
        $categoryIds = $this->categoryIdsFor($profile);
        $custom = (bool) $profile->accepts_custom_requests;
        if (($categoryIds === [] && ! $custom) || $profile->isSuspendedByStrikes() || $profile->workLatitude() === null || $profile->workLongitude() === null) {
            return collect();
        }

        $radius = $this->radiusFor($profile);
        // Around where they work today: their work location, else their base.
        $lat = (float) $profile->workLatitude();
        $lng = (float) $profile->workLongitude();
        $dLat = $radius / self::KM_PER_DEGREE_LAT;
        $dLng = $radius / (self::KM_PER_DEGREE_LAT * max(cos(deg2rad($lat)), 0.01));

        return QuoteRequest::query()
            ->acceptingBids()
            // Emergency requests only for professionals who opted in.
            ->when(! $profile->offers_emergency_service, fn ($q) => $q->where('urgency', '!=', 'emergency'))
            ->where('customer_id', '!=', $profile->user_id)
            ->whereNotIn('customer_id', app(Safety::class)->blockedIds((int) $profile->user_id))
            ->where(fn ($q) => $q
                ->whereIn('service_category_id', $categoryIds)
                ->orWhereHas('category', fn ($c) => $c->whereIn('parent_id', $categoryIds))
                // Custom requests reach every professional who takes them.
                ->when($custom, fn ($q) => $q->orWhereHas('category', fn ($c) => $c->where('is_custom', true))))
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->with(['category', 'city', 'area'])
            ->latest()
            ->limit($limit * 2)
            ->get()
            ->map(function (QuoteRequest $request) use ($profile) {
                $request->setAttribute('distance_km', $profile->distanceTo($request->latitude, $request->longitude));

                return $request;
            })
            ->filter(fn (QuoteRequest $r) => $r->distance_km !== null && $r->distance_km <= $radius)
            ->sortBy('distance_km')
            ->take($limit)
            ->values();
    }

    /** Whether this professional is allowed to bid on this request. */
    public function canBid(TechnicianProfile $profile, QuoteRequest $request): bool
    {
        if (! $profile->isVerified() || $profile->isSuspendedByStrikes() || (int) $request->customer_id === (int) $profile->user_id || ! $request->isAcceptingBids()) {
            return false;
        }
        if (app(Safety::class)->blockedBetween((int) $request->customer_id, (int) $profile->user_id)) {
            return false;
        }
        // Commission owed reached the limit: no new jobs or alerts until it is paid.
        if (app(ProWallet::class)->isBlocked($profile)) {
            return false;
        }
        // Emergency requests go only to professionals who opted in to them.
        if ($request->urgency === 'emergency' && ! $profile->offers_emergency_service) {
            return false;
        }

        $categoryIds = $this->categoryIdsFor($profile);
        $request->loadMissing('category');
        $inTrade = $request->category?->is_custom
            ? (bool) $profile->accepts_custom_requests
            : in_array((int) $request->service_category_id, $categoryIds, true)
                || in_array((int) $request->category?->parent_id, $categoryIds, true);

        $distance = $profile->distanceTo($request->latitude, $request->longitude);

        return $inTrade && $distance !== null && $distance <= $this->radiusFor($profile);
    }
}
