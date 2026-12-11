<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\UserResource;
use App\Services\Notifications\Notifier;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * What a signed-in person changes about their own account: their name,
 * city and language (alerts arrive in it), their password, and which push
 * alerts they get. Email and phone stay as registered (they identify the
 * account); support changes them on request.
 */
class AccountSettingsController extends Controller
{
    /** The alerts a person can switch off, by who receives them. */
    private const ALERTS = [
        Notifier::NEW_OFFER => 'customer',
        Notifier::JOB_UPDATE => 'both',
        Notifier::MESSAGE => 'both',
        Notifier::NEW_JOB => 'pro',
        Notifier::OFFER_ACCEPTED => 'pro',
        Notifier::REVIEW => 'pro',
        Notifier::VERIFICATION => 'pro',
        Notifier::WALLET => 'pro',
    ];

    /** `PATCH /auth/me` — any of `name`, `city_id`, `locale` (en|ur). */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'city_id' => ['sometimes', 'nullable', 'integer', Rule::exists('cities', 'id')->where('is_active', 1)],
            'locale' => ['sometimes', Rule::in(['en', 'ur'])],
        ], ['name.min' => 'Enter your name.']);

        $user = $request->user();
        if (array_key_exists('name', $data)) {
            $data['name'] = trim(preg_replace('/\s+/', ' ', (string) $data['name']) ?? '');
        }
        $user->forceFill($data)->save();

        return ApiResponse::success(new UserResource($user->load(['city', 'profile'])), 'Saved.');
    }

    /** `POST /auth/password` — `current_password`, `password`, `password_confirmation`. Other devices are signed out. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ], ['password.confirmed' => 'The two new passwords do not match.']);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'That is not your current password.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Choose a password different from the current one.']);
        }

        $user->forceFill(['password' => $data['password']])->save();

        // Sign out everywhere else; this device stays signed in.
        $current = $user->currentAccessToken();
        $user->tokens()->when($current && isset($current->id), fn ($q) => $q->where('id', '!=', $current->id))->delete();

        return ApiResponse::success(null, 'Password changed. Other devices have been signed out.');
    }

    /** `GET /notifications/preferences` — each alert this person can get, and whether push is on. */
    public function preferences(Request $request): JsonResponse
    {
        $user = $request->user();
        $saved = DB::table('notification_preferences')->where('user_id', $user->id)->pluck('push', 'notification_type');
        $isPro = $user->technicianProfile()->exists();

        return ApiResponse::success(collect(self::ALERTS)
            ->filter(fn (string $for) => $for !== 'pro' || $isPro)
            ->map(fn (string $for, string $type) => [
                'type' => $type,
                'for' => $for,
                'push' => ! $saved->has($type) || (bool) $saved[$type],
            ])
            ->values()
            ->all());
    }

    /** `PATCH /notifications/preferences` — `{ "push": { "new_offer": false, ... } }`. The inbox always keeps every alert. */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'push' => ['required', 'array'],
            'push.*' => ['boolean'],
        ]);
        $user = $request->user();
        foreach ($data['push'] as $type => $on) {
            if (! array_key_exists($type, self::ALERTS)) {
                continue;
            }
            DB::table('notification_preferences')->updateOrInsert(
                ['user_id' => $user->id, 'notification_type' => $type],
                ['push' => (bool) $on, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return $this->preferences($request);
    }
}
