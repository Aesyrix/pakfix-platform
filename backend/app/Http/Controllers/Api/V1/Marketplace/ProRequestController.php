<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Enums\QuoteStatus;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Marketplace\StoreQuoteRequest;
use App\Http\Resources\V1\JobRequestResource;
use App\Http\Resources\V1\QuoteResource;
use App\Models\Quote;
use App\Models\QuoteRequest;
use App\Models\TechnicianProfile;
use App\Services\Marketplace\Bidding;
use App\Services\Marketplace\RequestMatcher;
use App\Services\Marketplace\TrackRecord;
use App\Services\Wallet\ProWallet;
use App\Services\Wallet\WalletSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The professional's side: nearby requests, sending offers, and their own
 * offers. Only verified professionals get past `profile()`.
 */
class ProRequestController extends Controller
{
    public function __construct(
        private readonly RequestMatcher $matcher,
        private readonly Bidding $bidding,
    ) {
    }

    /** `GET /pro/requests` — open requests in reach, nearest first. */
    public function nearby(Request $request): JsonResponse
    {
        $profile = $this->profile($request);
        $wallet = app(ProWallet::class);
        // Commission owed reached the limit: no new jobs until it is paid.
        $blocked = $wallet->isBlocked($profile);
        $requests = $blocked ? collect() : $this->matcher->nearby($profile);
        $this->attachMyQuotes($profile, $requests->all());

        // Each customer's track record, with a few grouped queries for the whole list.
        $records = app(TrackRecord::class)->forCustomers($requests->pluck('customer_id')->all());
        $requests->each(fn ($r) => $r->setAttribute('customer_record', $records[$r->customer_id] ?? null));

        return ApiResponse::success(JobRequestResource::collection($requests), meta: [
            'radius_km' => $this->matcher->radiusFor($profile),
            'commission_blocked' => $blocked,
            // PakFix's share of a job's total, shown when the pro prices an offer.
            'commission_percent' => app(WalletSettings::class)->percent(),
            'commission_message' => $blocked ? $wallet->blockedMessage($profile) : null,
        ]);
    }

    /** `GET /pro/requests/{uuid}` */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $profile = $this->profile($request);
        $jobRequest = QuoteRequest::where('uuid', $uuid)->with(['category', 'city', 'area', 'customer', 'booking'])->firstOrFail();

        $hasQuoted = $jobRequest->quotes()->where('technician_profile_id', $profile->id)->exists();
        $wallet = app(ProWallet::class);
        if (! $hasQuoted && $wallet->isBlocked($profile)) {
            abort(403, $wallet->blockedMessage($profile));
        }
        if (! $hasQuoted && ! $this->matcher->canBid($profile, $jobRequest)) {
            abort(404, 'That request is not available.');
        }

        $jobRequest->setAttribute('distance_km', $profile->distanceTo($jobRequest->latitude, $jobRequest->longitude));
        $this->attachMyQuotes($profile, [$jobRequest]);

        return ApiResponse::success(new JobRequestResource($jobRequest));
    }

    /** `POST /pro/requests/{uuid}/quotes` */
    public function quote(StoreQuoteRequest $request, string $uuid): JsonResponse
    {
        $profile = $this->profile($request);
        $jobRequest = QuoteRequest::where('uuid', $uuid)->firstOrFail();

        $quote = $this->bidding->placeQuote($profile, $jobRequest, $request->validated());

        return ApiResponse::created(new QuoteResource($quote), 'Offer sent. The customer will see it right away.');
    }

    /** `GET /pro/quotes` — this professional's offers, newest first. */
    public function myQuotes(Request $request): JsonResponse
    {
        $profile = $this->profile($request, requireVerified: false);

        $quotes = Quote::query()
            ->where('technician_profile_id', $profile->id)
            ->whereNotNull('quote_request_id')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->with(['request.category', 'request.city', 'request.area', 'request.booking', 'booking'])
            ->latest()
            ->paginate(min($request->integer('per_page', 20), 50));

        return ApiResponse::success(QuoteResource::collection($quotes));
    }

    /** `POST /pro/quotes/{uuid}/withdraw` */
    public function withdraw(Request $request, string $uuid): JsonResponse
    {
        $profile = $this->profile($request, requireVerified: false);
        $quote = Quote::where('uuid', $uuid)->where('technician_profile_id', $profile->id)->firstOrFail();

        return ApiResponse::success(new QuoteResource($this->bidding->withdrawQuote($quote)), 'Offer withdrawn.');
    }

    private function profile(Request $request, bool $requireVerified = true): TechnicianProfile
    {
        $profile = $request->user()->technicianProfile;

        if ($profile === null) {
            abort(403, 'Set up your professional profile to see nearby jobs.');
        }

        if ($requireVerified && ! $profile->isVerified()) {
            // Same wording as the app and the website's Jobs pages.
            abort(403, match ($profile->verification_status) {
                VerificationStatus::Pending => "We're checking your documents, usually within 24 hours. You'll start receiving jobs once you're verified.",
                VerificationStatus::Rejected, VerificationStatus::MoreInfoRequested => 'Your verification needs attention. Open Verification to see what to fix and send it again.',
                default => 'Complete verification to receive jobs. Add your trades, CNIC and a selfie, and PakFix will review them.',
            });
        }

        return $profile;
    }

    /** @param list<QuoteRequest> $requests */
    private function attachMyQuotes(TechnicianProfile $profile, array $requests): void
    {
        if ($requests === []) {
            return;
        }

        $mine = Quote::query()
            ->where('technician_profile_id', $profile->id)
            ->whereIn('quote_request_id', array_map(fn (QuoteRequest $r) => $r->id, $requests))
            ->whereIn('status', [QuoteStatus::Sent->value, QuoteStatus::Accepted->value, QuoteStatus::Rejected->value])
            ->with('booking')
            ->latest()
            ->get()
            ->unique('quote_request_id')
            ->keyBy('quote_request_id');

        foreach ($requests as $r) {
            $r->setRelation('myQuote', $mine->get($r->id));
        }
    }
}
