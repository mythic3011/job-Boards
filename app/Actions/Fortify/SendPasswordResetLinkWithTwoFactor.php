<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SendPasswordResetLinkWithTwoFactor
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TwoFactorService $twoFactorService,
    ) {}

    /**
     * Send a password reset link with 2FA verification.
     *
     * Unknown accounts, accounts without 2FA, and bad codes all return the
     * same status so the response cannot be used to enumerate users.
     */
    public function __invoke(array $input): array
    {
        $identifier = trim((string) ($input['login'] ?? $input['email'] ?? ''));
        if ($identifier === '') {
            throw ValidationException::withMessages([
                'login' => ['Please enter your username or email address.'],
            ]);
        }

        $key = 'password-reset-2fa:'.Str::transliterate(Str::lower($identifier));
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages([
                'login' => ["Too many attempts. Please try again in {$seconds} seconds."],
            ]);
        }

        $user = User::query()
            ->where('login_id', $identifier)
            ->orWhere('email', Str::lower($identifier))
            ->first();

        if (! $user || ! $this->twoFactorService->isEnabled($user)) {
            return $this->neutralResetResponse($key);
        }

        $verifiedWith = '2fa_code';
        if (empty($input['code']) && empty($input['recovery_code'])) {
            return $this->neutralResetResponse($key);
        }

        if (! empty($input['code'])) {
            $verified = $this->twoFactorService->verifyCode($user, (string) $input['code']);
            if (! $verified) {
                $this->auditLogger->logSecurityEvent(
                    eventType: 'password_reset.invalid_2fa_code',
                    request: request(),
                    userId: $user->id,
                    meta: ['ip' => request()->ip()]
                );

                return $this->neutralResetResponse($key);
            }
        } else {
            $verified = $this->twoFactorService->verifyAndConsumeRecoveryCode($user, (string) $input['recovery_code']);
            if (! $verified) {
                $this->auditLogger->logSecurityEvent(
                    eventType: 'password_reset.invalid_recovery_code',
                    request: request(),
                    userId: $user->id,
                    meta: ['ip' => request()->ip()]
                );

                return $this->neutralResetResponse($key);
            }
            $verifiedWith = 'recovery_code';
        }

        if (app()->environment('local')) {
            Password::createToken($user);
            RateLimiter::clear($key);

            Log::debug('Password reset token generated (LOCAL ONLY)', [
                'token_generated' => true,
                'user_id' => $user->id,
            ]);

            $this->auditLogger->logSecurityEvent(
                eventType: 'password_reset.link_generated',
                request: request(),
                userId: $user->id,
                meta: [
                    'ip' => request()->ip(),
                    'verified_with' => $verifiedWith,
                ]
            );

            return [
                'status' => Password::RESET_LINK_SENT,
                'local' => true,
            ];
        }

        $status = Password::sendResetLink(['email' => $user->email]);

        if ($status === Password::RESET_LINK_SENT) {
            RateLimiter::clear($key);

            $this->auditLogger->logSecurityEvent(
                eventType: 'password_reset.link_sent',
                request: request(),
                userId: $user->id,
                meta: [
                    'ip' => request()->ip(),
                    'verified_with' => $verifiedWith,
                ]
            );

            return [
                'status' => $status,
                'local' => false,
            ];
        }

        return $this->neutralResetResponse($key);
    }

    /**
     * @return array{status: string, local: bool}
     */
    private function neutralResetResponse(string $key): array
    {
        RateLimiter::hit($key, 300);

        return [
            'status' => Password::RESET_LINK_SENT,
            'local' => app()->environment('local'),
        ];
    }
}
