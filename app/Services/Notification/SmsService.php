<?php

namespace App\Services\Notification;

use App\Services\User\SriLankaPhoneNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Pluggable SMS delivery service supporting Dialog eSMS API v2 and a 'log' driver.
 * Automated tests always use the 'log' driver and never send real SMS.
 */
class SmsService
{
    /**
     * Send an SMS message to a Sri Lankan E.164 phone number (+94XXXXXXXXX).
     */
    public function send(string $phone, string $message): array
    {
        $normalized = SriLankaPhoneNormalizer::normalize($phone);
        if (! $normalized || ! preg_match('/^\+94[0-9]{9}$/', $normalized)) {
            throw new InvalidArgumentException("Invalid Sri Lankan phone number [{$phone}]. Expected +94XXXXXXXXX.");
        }

        if (strlen($message) > 160) {
            throw new InvalidArgumentException('SMS message exceeds 160-character GSM limit.');
        }

        $driver = app()->runningUnitTests()
            ? 'log'
            : strtolower((string) config('sms.driver', 'log'));

        return match ($driver) {
            'log' => $this->sendViaLog($normalized, $message),
            'dialog' => $this->sendViaDialog($normalized, $message),
            default => throw new InvalidArgumentException("Unsupported SMS driver [{$driver}]."),
        };
    }

    protected function sendViaLog(string $phone, string $message): array
    {
        $redacted = preg_replace('/(Pass:\s*)\S+/i', '$1[REDACTED]', $message) ?? '[REDACTED]';

        Log::info('[SMS:log] Dispatched SMS', [
            'to' => $phone,
            'sender_id' => config('sms.dialog.mask', config('sms.sender_id', 'GIAM')),
            'length' => strlen($message),
            'message' => $redacted,
        ]);

        return ['driver' => 'log', 'to' => $phone, 'status' => 'logged'];
    }

    protected function getDialogAccessToken(): string
    {
        $cached = Cache::get('dialog_sms_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $baseUrl = rtrim((string) config('sms.dialog.url', 'https://esms.dialog.lk'), '/');
        $username = (string) config('sms.dialog.username', '');
        $password = (string) config('sms.dialog.password', '');

        if ($username === '' || $password === '') {
            throw new \RuntimeException('Dialog SMS credentials (DIALOG_SMS_USERNAME / DIALOG_SMS_PASSWORD) are not configured.');
        }

        $response = Http::timeout(10)->post($baseUrl . '/api/v2/user/login', [
            'username' => $username,
            'password' => $password,
        ]);

        $data = $response->json();
        if ($response->successful() && ($data['status'] ?? null) === 'success' && ! empty($data['token'])) {
            $expirationSeconds = (int) ($data['expiration'] ?? 43200);
            Cache::put('dialog_sms_token', $data['token'], now()->addSeconds(max(60, $expirationSeconds - 60)));

            return $data['token'];
        }

        throw new \RuntimeException('Dialog SMS login failed (HTTP ' . $response->status() . '): ' . $response->body());
    }

    protected function sendViaDialog(string $phone, string $message): array
    {
        $token = $this->getDialogAccessToken();
        $baseUrl = rtrim((string) config('sms.dialog.url', 'https://esms.dialog.lk'), '/');
        $sendUrl = $baseUrl . '/api/v2/sms';
        $mask = (string) config('sms.dialog.mask', 'GIAM');
        $mobile9Digits = substr($phone, 3); // +94762570074 -> 762570074
        $transactionId = time() . random_int(100, 999);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ])->timeout(15)->post($sendUrl, [
            'msisdn' => [['mobile' => $mobile9Digits]],
            'sourceAddress' => $mask,
            'message' => $message,
            'transaction_id' => $transactionId,
            'payment_method' => 0,
        ]);

        $data = $response->json();
        if (! $response->successful() || ($data['status'] ?? null) !== 'success') {
            throw new \RuntimeException('Dialog SMS send failed (HTTP ' . $response->status() . '): ' . $response->body());
        }

        return [
            'driver' => 'dialog',
            'to' => $phone,
            'status' => 'sent',
            'transaction_id' => $transactionId,
            'response' => $data,
        ];
    }
}
