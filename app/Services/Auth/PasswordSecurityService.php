<?php

namespace App\Services\Auth;

use App\Mail\NewAccountCredentialsMail;
use App\Mail\PasswordResetLinkMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Notification\SmsService;
use App\Services\Sync\DataProjectionService;
use App\Services\User\SriLankaPhoneNormalizer;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Service governing password policy enforcement, cryptographically secure
 * temporary password generation, and self-service password reset tokens.
 */
class PasswordSecurityService
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected DataProjectionService $projectionService
    ) {}

    /**
     * Generate a cryptographically secure temporary password satisfying password policy.
     *
     * @return string
     */
    public function generateTemporaryPassword(): string
    {
        // Generate a 16-character password with letters, numbers, and symbols
        $pwd = Str::password(16, letters: true, numbers: true, symbols: true, spaces: false);

        // Ensure all policy requirements are strictly satisfied
        if (! preg_match('/[A-Z]/', $pwd)) {
            $pwd .= 'A';
        }
        if (! preg_match('/[a-z]/', $pwd)) {
            $pwd .= 'a';
        }
        if (! preg_match('/[0-9]/', $pwd)) {
            $pwd .= '9';
        }
        if (! preg_match('/[^A-Za-z0-9]/', $pwd)) {
            $pwd .= '@';
        }

        return $pwd;
    }

    /**
     * Generate a 10-character alphanumeric temporary password safe for SMS delivery
     * (no symbols, no look-alike characters 0, O, 1, l, I).
     */
    public function generateSmsTemporaryPassword(): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $all = $upper . $lower . $digits;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];

        for ($i = 3; $i < 10; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Fisher-Yates shuffle with random_int
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Deliver temporary password via email (preferred) or SMS to linked employee's phone_primary.
     *
     * @return string Delivery channel used ('email' or 'sms')
     * @throws HttpException When neither email nor employee phone_primary is available
     */
    public function deliverTemporaryPassword(User $user, string $tempPassword, bool $isReset = false, ?User $actor = null): string
    {
        $expiresAt = $user->temp_password_expires_at ?? now()->addHours((int) config('auth.temp_password_expiry_hours', 72));
        $expirySriLanka = $expiresAt->copy()->timezone('Asia/Colombo')->format('j M Y, g:i A');

        if (! empty($user->email)) {
            $frontendUrl = config('app.frontend_url');
            $loginUrl = rtrim((string) $frontendUrl, '/') . '/login';

            try {
                $defaultMailer = config('mail.default');
                if (! app()->runningUnitTests() && $defaultMailer === 'smtp' && empty(config('mail.mailers.smtp.username'))) {
                    $user->credential_delivery = [
                        'status' => 'skipped',
                        'channel' => 'email',
                        'message' => 'Credentials email delivery skipped: SMTP credentials not configured.',
                    ];
                } else {
                    Mail::to($user->email)->send(new NewAccountCredentialsMail($user, $tempPassword, $loginUrl, $isReset, $expiresAt));
                    $user->credential_delivery = [
                        'status' => 'submitted',
                        'channel' => 'email',
                        'message' => 'Temporary password email submitted to mail transport.',
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to send temporary password email.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
                $user->credential_delivery = [
                    'status' => 'failed',
                    'channel' => 'email',
                    'message' => 'Temporary password email failed: ' . $e->getMessage(),
                ];
            }

            $this->auditLogger->log(
                action: $isReset ? 'TEMP_PASSWORD_RESET_DELIVERED' : 'TEMP_PASSWORD_DELIVERED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'delivery_channel' => 'email',
                    'recipient_email' => $user->email,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            return 'email';
        }

        $user->loadMissing('employee');
        $rawPhone = $user->employee?->phone_primary;
        $phone = SriLankaPhoneNormalizer::normalize($rawPhone);

        if (! empty($phone)) {
            $prefix = $isReset
                ? 'GIAM: Temp password reset.'
                : 'GIAM: Your account is ready.';
            $smsText = "{$prefix} User: {$user->username} Pass: {$tempPassword}. Expires {$expirySriLanka} SL time. Change on login.";
            if (strlen($smsText) > 160) {
                $smsText = "{$prefix} User: {$user->username} Pass: {$tempPassword}. Exp: {$expirySriLanka}.";
            }

            $auditStatus = 'SUCCESS';
            try {
                app(SmsService::class)->send($phone, $smsText);

                $user->credential_delivery = [
                    'status' => 'submitted',
                    'channel' => 'sms',
                    'message' => 'Temporary password SMS submitted.',
                ];
            } catch (\Throwable $e) {
                $auditStatus = 'FAILED';
                Log::warning('Failed to send temporary password SMS.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
                $user->credential_delivery = [
                    'status' => 'failed',
                    'channel' => 'sms',
                    'message' => 'Temporary password SMS delivery failed: ' . $e->getMessage(),
                ];
            }

            $this->auditLogger->log(
                action: $isReset ? 'TEMP_PASSWORD_RESET_DELIVERED' : 'TEMP_PASSWORD_DELIVERED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'delivery_channel' => 'sms',
                    'recipient_phone' => $phone,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'delivery_status' => $user->credential_delivery['status'],
                ],
                status: $auditStatus,
                actorUserId: $actor?->id
            );

            return 'sms';
        }

        throw new HttpException(422, 'User must have an email address or a linked employee phone_primary to receive a temporary password.');
    }

    /**
     * Enforce maximum of 2 voluntary password changes per 30-day window.
     *
     * @throws HttpException
     */
    public function enforcePasswordChangeLimit(User $user): void
    {
        if ($user->password_change_window_start === null || $user->password_change_window_start->lt(now()->subDays(30))) {
            return;
        }

        if ((int) $user->password_change_count >= 2) {
            throw new HttpException(429, 'You have reached the maximum of 2 password changes within 30 days. Please contact HR for a new temporary password.');
        }
    }

    /**
     * Record a password change for the 30-day rate limit.
     * Forced first-login/temp password changes do not consume the voluntary quota.
     */
    public function recordPasswordChange(User $user, bool $wasForcedTempChange): void
    {
        if ($wasForcedTempChange) {
            return;
        }

        if ($user->password_change_window_start === null || $user->password_change_window_start->lt(now()->subDays(30))) {
            $user->password_change_window_start = now();
            $user->password_change_count = 1;
        } else {
            $user->password_change_count = (int) ($user->password_change_count ?? 0) + 1;
        }
    }

    /**
     * Authoritative backend validation of password policy:
     * Minimum 8 characters, at least 1 uppercase, 1 lowercase, 1 digit, 1 special character.
     *
     * @param string $password
     * @return void
     * @throws HttpException
     */
    public function enforcePasswordPolicy(string $password): void
    {
        if (strlen($password) < 8) {
            throw new HttpException(422, 'Password must be at least 8 characters long.');
        }
        if (! preg_match('/[A-Z]/', $password)) {
            throw new HttpException(422, 'Password must contain at least one uppercase letter.');
        }
        if (! preg_match('/[a-z]/', $password)) {
            throw new HttpException(422, 'Password must contain at least one lowercase letter.');
        }
        if (! preg_match('/[0-9]/', $password)) {
            throw new HttpException(422, 'Password must contain at least one number.');
        }
        if (! preg_match('/[^A-Za-z0-9]/', $password)) {
            throw new HttpException(422, 'Password must contain at least one special character.');
        }
    }

    /**
     * Request a self-service password reset.
     * Guaranteed enumeration-safe: public response does not leak existence or reset-restricted state.
     *
     * @param string $identifier
     * @param string|null $ip
     * @return array<string, string>
     */
    public function requestSelfServiceReset(string $identifier, ?string $ip = null): array
    {
        $user = User::where('username', $identifier)
            ->orWhere('email', $identifier)
            ->first();

        // If user exists and can perform self-service reset (< 3 resets)
        if ($user && $user->is_active && $user->can_login) {
            if ($user->self_service_reset_count < 3) {
                // Invalidate all previous active reset tokens for this user
                PasswordResetToken::where('user_id', $user->id)->delete();

                // Generate raw token and store its SHA-256 hash
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                PasswordResetToken::create([
                    'user_id' => $user->id,
                    'token_hash' => $tokenHash,
                    'expires_at' => now()->addMinutes(15),
                    'created_at' => now(),
                ]);

                // Send email if real mail configuration is provided (never log token)
                $this->sendResetEmailSafe($user, $rawToken);

                $this->auditLogger->log(
                    action: 'USER_PASSWORD_RESET_REQUESTED',
                    entityType: 'User',
                    entityId: (string) $user->id,
                    actorUserId: null,
                    metadata: ['ip' => $ip]
                );
            }
        }

        // Always return enumeration-safe message
        return [
            'status' => 'success',
            'message' => 'If a valid account matches that identifier, password reset instructions have been dispatched.',
        ];
    }

    /**
     * Redeem a self-service password reset token.
     * Transactional single-use token redemption with row locking.
     *
     * @param string $rawToken
     * @param string $newPassword
     * @param string|null $ip
     * @return User
     * @throws HttpException
     */
    public function redeemResetToken(string $rawToken, string $newPassword, ?string $ip = null): User
    {
        $this->enforcePasswordPolicy($newPassword);

        $tokenHash = hash('sha256', $rawToken);

        return DB::transaction(function () use ($tokenHash, $newPassword, $ip) {
            // Lock and retrieve token record
            $tokenRecord = PasswordResetToken::where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $tokenRecord) {
                throw new HttpException(422, 'Invalid or expired password reset token.');
            }

            if ($tokenRecord->expires_at < now()) {
                $tokenRecord->delete();
                throw new HttpException(422, 'Password reset token has expired. Please request a new reset.');
            }

            $user = User::where('id', $tokenRecord->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $user->is_active || ! $user->can_login) {
                $tokenRecord->delete();
                throw new HttpException(403, 'Account is inactive or login disabled.');
            }

            // Immediately destroy the token (single use)
            $tokenRecord->delete();

            // Enforce lifetime 3-reset cap
            if ($user->self_service_reset_count >= 3) {
                throw new HttpException(422, 'Self-service password reset limit reached. Please request administrator assistance.');
            }

            // Increment reset count, update password, clear must_change_password
            $user->self_service_reset_count += 1;
            $user->password = Hash::make($newPassword);
            $user->must_change_password = false;
            $user->temp_password_expires_at = null;
            $user->password_changed_at = now();
            $user->failed_login_attempts = 0;
            $user->lockout_until = null;
            $user->save();

            $this->auditLogger->log(
                action: 'USER_PASSWORD_RESET_SELF_SERVICE',
                entityType: 'User',
                entityId: (string) $user->id,
                actorUserId: $user->id,
                metadata: [
                    'ip' => $ip,
                    'self_service_reset_count' => $user->self_service_reset_count,
                ]
            );

            // Trigger credential verifier projection to active projects
            $this->projectionService->syncCredentialChange($user, $user->password);

            // Sign the user out everywhere (JWTs, web sessions, remember-me)
            app(\App\Services\Auth\SessionRevocationService::class)->revokeAll($user, 'PASSWORD_RESET_SELF_SERVICE');

            return $user;
        });
    }

    /**
     * Safely dispatch reset email without leaking secrets into logs if unconfigured.
     */
    protected function sendResetEmailSafe(User $user, string $rawToken): void
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $resetUrl = "{$frontendUrl}/reset-password?token={$rawToken}";

        try {
            // Check if mail credentials configured
            if (! app()->runningUnitTests() && config('mail.default') === 'smtp' && empty(config('mail.mailers.smtp.username'))) {
                // Outlook delivery blocked by configuration - do not log token
                return;
            }

            Mail::to($user->email)->send(new PasswordResetLinkMail($user, $resetUrl));
        } catch (\Throwable $e) {
            Log::warning('Failed to send password reset email.', [
                'user_id' => $user->id,
                'exception_class' => get_class($e),
                'error_code' => $e->getCode(),
            ]);
        }
    }
}
