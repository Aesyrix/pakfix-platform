<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Models\City;
use App\Models\User;
use Database\Seeders\LocationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Changing one's name, city, language, password and push alerts. */
class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LocationSeeder::class, RolePermissionSeeder::class, SettingsSeeder::class]);
        $this->user = User::factory()->create(['name' => 'Ayesha', 'password' => 'old-password-1']);
        $this->user->forceFill(['status' => 'active'])->save();
        $this->user->assignRole(UserRole::Customer->value);
    }

    public function test_name_city_and_language_can_be_changed(): void
    {
        $islamabad = City::where('slug', 'islamabad')->firstOrFail();

        $this->actingAs($this->user)->patchJson('/api/v1/auth/me', ['name' => '  Ayesha   Siddiqui ', 'city_id' => $islamabad->id, 'locale' => 'ur'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ayesha Siddiqui');
        $this->assertSame('ur', $this->user->fresh()->locale);
        $this->assertSame($islamabad->id, $this->user->fresh()->city_id);

        $this->actingAs($this->user)->patchJson('/api/v1/auth/me', ['locale' => 'fr', 'name' => 'A'])
            ->assertUnprocessable()->assertJsonValidationErrors(['locale', 'name']);
    }

    public function test_the_password_changes_only_with_the_current_one(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->actingAs($this->user)->postJson('/api/v1/auth/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
            'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->actingAs($this->user)->postJson('/api/v1/auth/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertOk();
        $this->assertTrue(Hash::check('new-password-2', $this->user->fresh()->password));
    }

    public function test_push_alerts_can_be_switched_off_by_kind(): void
    {
        $types = collect($this->actingAs($this->user)->getJson('/api/v1/notifications/preferences')->assertOk()->json('data'))->pluck('type');
        $this->assertContains('new_offer', $types->all());
        $this->assertNotContains('new_job', $types->all(), 'Pro alerts are not offered to a customer.');

        $this->actingAs($this->user)->patchJson('/api/v1/notifications/preferences', ['push' => ['new_offer' => false, 'not_a_type' => false]])
            ->assertOk();
        $prefs = collect($this->actingAs($this->user)->getJson('/api/v1/notifications/preferences')->json('data'))->keyBy('type');
        $this->assertFalse($prefs['new_offer']['push']);
        $this->assertTrue($prefs['message']['push']);
        $this->assertDatabaseMissing('notification_preferences', ['notification_type' => 'not_a_type']);
    }
}
