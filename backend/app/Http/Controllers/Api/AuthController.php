<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Models\Role;

use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = User::query()->create($data);
        $customerRole = Role::query()->where('code', 'customer')->first();
        if ($customerRole) {
            $user->roles()->syncWithoutDetaching([$customerRole->id => ['assigned_at' => now()]]);
        }
        $this->issueEmailCode($user);

        return response()->json([
            'message' => 'Account created. A verification code has been sent to your email address.',
            'user' => $user,
            'email_verification_required' => true,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:120'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            if ($user) { $this->recordAudit($request, $user, 'auth.login_failed'); }
            throw ValidationException::withMessages([
                'email' => ['The supplied credentials are incorrect.'],
            ]);
        }

        if (! $user->email_verified_at) {
            throw ValidationException::withMessages([
                'email' => ['Please verify your email address using the OTP sent by CHACHA before signing in.'],
            ]);
        }

        $this->recordAudit($request, $user, 'auth.login_succeeded');
        $token = $user->createToken($data['device_name'] ?? 'chacha-customer')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
            'token_type' => 'Bearer',
        ]);
    }


    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'code' => ['required', 'digits:6'],
            'device_name' => ['sometimes', 'string', 'max:120'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => ['The verification request is invalid or expired.']]);
        }
        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email address is already verified.']);
        }

        $verified = DB::transaction(function () use ($user, $data): bool {
            $record = DB::table('email_verification_codes')->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $record || now()->greaterThan($record->expires_at) || $record->attempts >= 5) {
                return false;
            }
            if (! \Illuminate\Support\Facades\Hash::check($data['code'], $record->code_hash)) {
                DB::table('email_verification_codes')->where('user_id', $user->id)->increment('attempts');
                return false;
            }

            $user->forceFill(['email_verified_at' => now()])->save();
            DB::table('email_verification_codes')->where('user_id', $user->id)->delete();
            return true;
        });

        if (! $verified) {
            throw ValidationException::withMessages(['code' => ['The verification code is invalid, expired, or locked. Request a new code.']]);
        }

        $token = $user->createToken($data['device_name'] ?? 'chacha-customer')->plainTextToken;
        return response()->json(['message' => 'Email verified successfully.', 'user' => $user->fresh(), 'token' => $token, 'token_type' => 'Bearer']);
    }

    public function resendEmailCode(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:255']]);
        $user = User::query()->where('email', $data['email'])->first();
        if (! $user) {
            return response()->json(['message' => 'If the account requires verification, a new code will be sent.']);
        }
        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email address is already verified.']);
        }

        $record = DB::table('email_verification_codes')->where('user_id', $user->id)->first();
        if ($record && $record->last_sent_at && now()->diffInSeconds($record->last_sent_at) < 60) {
            throw ValidationException::withMessages(['email' => ['Please wait at least 60 seconds before requesting another code.']]);
        }
        $this->issueEmailCode($user);
        return response()->json(['message' => 'A new verification code has been sent if the account exists.']);
    }

    private function recordAudit(Request $request, User $user, string $action): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $user->id,
            'business_id' => null,
            'action' => $action,
            'subject_type' => User::class,
            'subject_id' => (string) $user->id,
            'metadata' => json_encode(['device_name' => $request->input('device_name')], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 2000),
            'created_at' => now(),
        ]);
    }

    private function issueEmailCode(User $user): void
    {
        $code = (string) random_int(100000, 999999);
        DB::table('email_verification_codes')->updateOrInsert(
            ['user_id' => $user->id],
            ['code_hash' => \Illuminate\Support\Facades\Hash::make($code), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'last_sent_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
        $user->notify(new \App\Notifications\EmailVerificationCode($code));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->recordAudit($request, $request->user(), 'auth.logout');
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }
}
