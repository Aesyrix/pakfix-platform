<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\CommissionPayment;
use App\Models\ServiceCategory;
use App\Models\TechnicianProfile;
use App\Models\TechnicianService;
use App\Models\User;
use App\Services\Marketplace\BookingFlow;
use Database\Seeders\LocationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\ServiceCategorySeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The professional's commission wallet: 25% of each confirmed job is owed to
 * PakFix; at Rs 1,000 owed the pro gets no new jobs; they pay to PakFix's
 * JazzCash and report it (screenshot, transaction ID); PakFix approves it
 * and they can work again.
 */
class ProWalletTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $pro;

    private TechnicianProfile $profile;

    private City $rawalpindi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LocationSeeder::class, ServiceCategorySeeder::class, RolePermissionSeeder::class, SettingsSeeder::class]);
        Storage::fake('local');
        $this->rawalpindi = City::where('slug', 'rawalpindi')->firstOrFail();
        $this->customer = $this->user(UserRole::Customer, 'Ayesha Siddiqui');
        [$this->pro, $this->profile] = $this->professional();
    }

    public function test_a_confirmed_job_adds_a_quarter_of_its_total_to_what_the_pro_owes(): void
    {
        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertOk()
            ->assertJsonPath('data.owed.minor', 0)
            ->assertJsonPath('data.commission_percent', 25)
            ->assertJsonPath('data.limit.display', 'Rs 1,000')
            ->assertJsonPath('data.blocked', false)
            ->assertJsonPath('data.payment_code', 'PFP-'.str_pad((string) $this->profile->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('data.pay_to.account_title', 'MUHAMMAD Shop')
            ->assertJsonPath('data.pay_to.account_number', '01365912392')
            ->assertJsonPath('data.pay_to.till_id', '9850080059');

        $booking = $this->bookedJob(250000);
        $this->actingAs($this->pro)->getJson("/api/v1/pro/bookings/{$booking->uuid}")
            ->assertJsonPath('data.commission.status', 'when_done')
            ->assertJsonPath('data.commission.amount.minor', 62500);

        $this->finish($booking);

        $this->actingAs($this->pro)->getJson("/api/v1/pro/bookings/{$booking->uuid}")
            ->assertJsonPath('data.commission.status', 'owed')
            ->assertJsonPath('data.commission.percent', 25);
        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.owed.display', 'Rs 625')
            ->assertJsonPath('data.entries.0.type', 'commission')
            ->assertJsonPath('data.entries.0.amount.minor', 62500)
            ->assertJsonPath('data.entries.0.job_total.minor', 250000)
            ->assertJsonPath('data.entries.0.booking.reference', $booking->reference);

        // The customer never sees PakFix's share.
        $this->assertArrayNotHasKey('commission', $this->actingAs($this->customer)->getJson("/api/v1/bookings/{$booking->uuid}")->json('data'));
    }

    public function test_at_the_limit_the_pro_gets_no_new_jobs_until_paid_and_approved(): void
    {
        $this->finish($this->bookedJob(250000));
        $this->finish($this->bookedJob(250000)); // Rs 1,250 owed
        $requestId = $this->postRequest(150000);

        $this->actingAs($this->pro)->getJson('/api/v1/pro/requests')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.commission_blocked', true)
            ->assertJsonPath('meta.commission_message', 'You owe PakFix Rs 1,250 in commission. Pay it in Wallet to receive new jobs again.');
        $this->actingAs($this->pro)->getJson("/api/v1/pro/requests/{$requestId}")->assertForbidden();
        $this->actingAs($this->pro)->postJson("/api/v1/pro/requests/{$requestId}/quotes", ['labour_minor' => 100000])
            ->assertUnprocessable()->assertJsonValidationErrors('quote');
        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')->assertJsonPath('data.blocked', true);

        // Reported, not yet checked: still blocked.
        $paymentId = $this->report(125000, 'JC1234567890')->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.waiting_check.minor', 125000);

        // PakFix finds it in the JazzCash statement and approves it.
        $admin = $this->user(UserRole::Admin, 'Admin');
        $this->actingAs($admin)->getJson('/api/v1/admin/wallet/payments')
            ->assertOk()
            ->assertJsonPath('data.payments.0.id', $paymentId)
            ->assertJsonPath('data.payments.0.transaction_id', 'JC1234567890')
            ->assertJsonPath('data.payments.0.pro.owed.minor', 125000);
        $this->actingAs($admin)->get("/api/v1/admin/wallet/payments/{$paymentId}/screenshot")->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/admin/wallet/payments/{$paymentId}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.owed.minor', 0)
            ->assertJsonPath('data.blocked', false)
            ->assertJsonPath('data.payments.0.status', 'approved')
            ->assertJsonPath('data.entries.0.type', 'payment');
        $this->actingAs($this->pro)->getJson('/api/v1/pro/requests')->assertJsonPath('data.0.id', $requestId);
        $this->assertDatabaseHas('inbox_notifications', ['user_id' => $this->pro->id, 'type' => 'wallet', 'route' => '/pro/wallet']);
    }

    public function test_a_payment_report_needs_a_screenshot_and_a_new_transaction_id(): void
    {
        $this->finish($this->bookedJob(250000));

        $this->actingAs($this->pro)->post('/api/v1/pro/wallet/payments', ['amount_minor' => 62500, 'transaction_id' => 'JC99887766'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('screenshot');
        $this->report(62500, 'bad id!')->assertUnprocessable()->assertJsonValidationErrors('transaction_id');
        $this->report(62500, 'JC99887766')->assertCreated();
        $this->report(62500, 'jc99887766')->assertUnprocessable()->assertJsonValidationErrors('transaction_id');
    }

    public function test_a_job_confirmed_before_the_wallet_existed_shows_no_commission(): void
    {
        $booking = $this->bookedJob(250000);
        $this->finish($booking);
        \App\Models\ProLedgerEntry::where('booking_id', $booking->id)->delete();

        $this->assertNull($this->actingAs($this->pro)->getJson("/api/v1/pro/bookings/{$booking->uuid}")->json('data.commission'));
    }

    public function test_nothing_can_be_reported_when_nothing_is_owed(): void
    {
        $this->report(50000, 'JC11112222')->assertUnprocessable()->assertJsonValidationErrors('payment');

        // Owed Rs 625; a report of it is waiting, so nothing more is owed.
        $this->finish($this->bookedJob(250000));
        $this->report(62500, 'JC11112222')->assertCreated();
        $this->report(10000, 'JC33334444')->assertUnprocessable()->assertJsonValidationErrors('payment');
    }

    public function test_a_rejected_payment_keeps_the_balance_and_tells_the_pro_why(): void
    {
        $this->finish($this->bookedJob(250000));
        $id = $this->report(62500, 'JC55555555')->json('data.id');
        $admin = $this->user(UserRole::Admin, 'Admin');

        $this->actingAs($admin)->postJson("/api/v1/admin/wallet/payments/{$id}/reject", ['reason' => 'Not found in the JazzCash statement.'])->assertOk();

        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.owed.minor', 62500)
            ->assertJsonPath('data.payments.0.status', 'rejected')
            ->assertJsonPath('data.payments.0.rejection_reason', 'Not found in the JazzCash statement.');
        // Checked once only.
        $this->actingAs($admin)->postJson("/api/v1/admin/wallet/payments/{$id}/approve")->assertUnprocessable();
        // The same transaction can be reported again after a rejection.
        $this->report(62500, 'JC55555555')->assertCreated();
    }

    public function test_a_refunded_job_takes_its_commission_off_again(): void
    {
        $booking = $this->bookedJob(250000);
        $this->finish($booking);
        $flow = app(BookingFlow::class);
        $flow->transition($booking->fresh(), BookingStatus::Disputed, null, 'system');
        $flow->transition($booking->fresh(), BookingStatus::Refunded, null, 'admin');

        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.owed.minor', 0)
            ->assertJsonPath('data.entries.0.type', 'reversal');
        $this->actingAs($this->pro)->getJson("/api/v1/pro/bookings/{$booking->uuid}")->assertJsonPath('data.commission.status', 'reversed');
    }

    public function test_admins_change_the_rate_limit_and_payment_details_including_the_qr(): void
    {
        $admin = $this->user(UserRole::Admin, 'Admin');
        $this->get('/api/v1/wallet/qr')->assertOk();

        $this->actingAs($admin)->patchJson('/api/v1/admin/wallet/settings', [
            'commission_percent' => 20,
            'block_limit' => 2000,
            'account_title' => 'PakFix Services',
            'account_number' => '03001234567',
            'till_id' => '1234567890',
        ])->assertOk()->assertJsonPath('data.commission_percent', 20)->assertJsonPath('data.block_limit', 2000);

        $this->actingAs($admin)->post('/api/v1/admin/wallet/settings/qr', ['qr' => UploadedFile::fake()->image('qr.png', 400, 400)], ['Accept' => 'application/json'])
            ->assertOk();
        $this->get('/api/v1/wallet/qr')->assertOk();

        $this->finish($this->bookedJob(100000));
        $this->actingAs($this->pro)->getJson('/api/v1/pro/wallet')
            ->assertJsonPath('data.owed.minor', 20000)
            ->assertJsonPath('data.limit.display', 'Rs 2,000')
            ->assertJsonPath('data.pay_to.account_title', 'PakFix Services');

        // Only PakFix staff.
        $this->actingAs($this->pro)->getJson('/api/v1/admin/wallet/settings')->assertForbidden();
        $this->actingAs($this->pro)->getJson('/api/v1/admin/wallet/payments')->assertForbidden();
        $this->actingAs($admin)->patchJson('/api/v1/admin/wallet/settings', ['commission_percent' => 90, 'block_limit' => 1, 'account_title' => 'X', 'account_number' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['commission_percent', 'account_title', 'account_number']);
    }

    // -----------------------------------------------------------------

    private function report(int $amount, string $transactionId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->pro)->post('/api/v1/pro/wallet/payments', [
            'amount_minor' => $amount,
            'transaction_id' => $transactionId,
            'screenshot' => UploadedFile::fake()->image('receipt.jpg', 600, 1200),
        ], ['Accept' => 'application/json']);
    }

    private function postRequest(int $offer = 0): string
    {
        return $this->actingAs($this->customer)->postJson('/api/v1/requests', array_filter([
            'service_category_id' => ServiceCategory::where('slug', 'plumbing')->firstOrFail()->uuid,
            'description' => 'Water is leaking under the kitchen sink and the cabinet floor is wet.',
            'address_line' => 'House 12, Street 4, Saddar',
            'latitude' => 33.5973,
            'longitude' => 73.0479,
            'customer_offer_minor' => $offer ?: null,
        ]))->assertCreated()->json('data.id');
    }

    private function bookedJob(int $labour): Booking
    {
        $requestId = $this->postRequest();
        $quoteId = $this->actingAs($this->pro)->postJson("/api/v1/pro/requests/{$requestId}/quotes", [
            'labour_minor' => $labour,
            'arrival_minutes' => 45,
        ])->assertCreated()->json('data.id');
        $bookingId = $this->actingAs($this->customer)->postJson("/api/v1/quotes/{$quoteId}/accept")->assertOk()->json('data.booking.id');

        return Booking::where('uuid', $bookingId)->firstOrFail();
    }

    private function finish(Booking $booking): void
    {
        foreach (['on_way', 'arrived', 'inspecting', 'working'] as $step) {
            $this->actingAs($this->pro)->postJson("/api/v1/pro/bookings/{$booking->uuid}/status", ['step' => $step])->assertOk();
        }
        $this->actingAs($this->pro)->postJson("/api/v1/pro/bookings/{$booking->uuid}/status", ['step' => 'completed', 'code' => $booking->fresh()->completion_code])
            ->assertOk()->assertJsonPath('data.status', 'customer_confirmed');
    }

    private function user(UserRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill([
            'phone' => '+923'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 'active',
            'city_id' => $this->rawalpindi->id,
        ])->save();
        $user->assignRole($role->value);

        return $user;
    }

    /** @return array{0: User, 1: TechnicianProfile} */
    private function professional(): array
    {
        $user = $this->user(UserRole::Technician, 'Pro '.Str::random(5));
        $profile = new TechnicianProfile;
        $profile->forceFill([
            'user_id' => $user->id,
            'slug' => 'pro-'.Str::lower(Str::random(8)),
            'city_id' => $this->rawalpindi->id,
            'latitude' => 33.5651,
            'longitude' => 73.0169,
            'service_radius_km' => 20,
            'verification_status' => VerificationStatus::Verified,
            'is_available' => true,
            'is_accepting_jobs' => true,
        ])->save();

        TechnicianService::create([
            'technician_profile_id' => $profile->id,
            'service_category_id' => ServiceCategory::where('slug', 'plumbing')->firstOrFail()->id,
            'is_active' => true,
        ]);

        return [$user, $profile];
    }
}
