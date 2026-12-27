<?php
declare(strict_types=1);

namespace Haleef\Payments;

use Haleef\Admin\AdminAuth;
use Haleef\Support\Env;
use RuntimeException;

final class StripeApi
{
    public static function mode(): ?string
    {
        $mode = Env::get('STRIPE_MODE', 'test');
        return in_array($mode, ['test','live'], true) ? $mode : null;
    }

    public static function origin(): string
    {
        $url = rtrim(trim(Env::get('APP_URL') ?? ''), '/');
        return preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $url) ? $url : '';
    }

    public static function configured(): bool
    {
        $mode = self::mode();
        return $mode !== null && ($mode==='live' || in_array(Env::get('APP_ENV'),['local','test','staging'],true)
                || self::productionTestEditionId() !== null)
            && function_exists('curl_init') && self::origin() !== ''
            && preg_match('/\A(?:sk|rk)_' . $mode . '_[A-Za-z0-9_]+\z/', Env::get('STRIPE_SECRET_KEY') ?? '') === 1
            && self::webhookSecret() !== '';
    }

    public static function productionTestEditionId(): ?int
    {
        if (self::mode() !== 'test' || Env::get('APP_ENV') !== 'production') return null;
        $id = filter_var(Env::get('STRIPE_PRODUCTION_TEST_EDITION_ID', ''), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $id === false ? null : $id;
    }

    public static function canCheckOutForEdition(int $editionId): bool
    {
        if (!self::configured()) return false;
        $testEdition = self::productionTestEditionId();
        return $testEdition === null || ($editionId === $testEdition && AdminAuth::user() !== null);
    }

    public static function webhookSecret(): string
    {
        $secret = Env::get('STRIPE_WEBHOOK_SECRET') ?? '';
        return preg_match('/\Awhsec_[A-Za-z0-9_]+\z/', $secret) ? $secret : '';
    }

    // V1 is limited to supported two-decimal currencies, matching the existing DB money model.
    public static function supportsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), ['AED','USD','EUR','GBP','SAR','QAR','CHF','CAD','AUD','INR','SGD','PKR','ZAR','HKD','NZD','EGP'], true);
    }

    public static function request(string $path, ?array $fields = null, ?string $key = null): array
    {
        $taxRequest = $path === '/tax/calculations' && $fields !== null;
        if (!self::configured() || (!$taxRequest && !preg_match('~\A/checkout/sessions(?:/cs_[A-Za-z0-9_]{1,240})?\z~', $path))) {
            throw new RuntimeException('Card payments are temporarily unavailable.');
        }
        $curl = curl_init('https://api.stripe.com/v1' . $path);
        if (!$curl) throw new RuntimeException('Card payments are temporarily unavailable.');
        try {
            $headers = ['Authorization: Bearer ' . Env::get('STRIPE_SECRET_KEY'), 'Accept: application/json'];
            if ($key !== null) $headers[] = 'Idempotency-Key: ' . $key;
            curl_setopt_array($curl, [CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>12, CURLOPT_FOLLOWLOCATION=>false]);
            if ($fields !== null) {
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&'));
            }
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $data = is_string($response) && $status >= 200 && $status < 300 ? json_decode($response, true) : null;
            if (!is_array($data)) {
                error_log(($path === '/tax/calculations' ? 'Stripe Tax calculation' : 'Stripe Checkout request') . ' did not complete (HTTP ' . $status . ').');
                throw new RuntimeException('Could not open card checkout. Please try again from this booking.');
            }
            return $data;
        } finally {
            curl_close($curl);
        }
    }

    /** Stripe v1 signatures authenticate the exact raw body and include a signed timestamp. */
    public static function authenticate(string $body, string $header, string $secret, int $now): bool
    {
        if ($secret === '' || strlen($header) > 4096) return false;
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$kind,$value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($kind === 't') {
                if ($timestamp !== null || !preg_match('/\A[0-9]{1,12}\z/', $value)) return false;
                $timestamp = $value;
            } elseif ($kind === 'v1' && preg_match('/\A[0-9a-f]{64}\z/', $value)) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || abs($now - (int)$timestamp) > 300) return false;
        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) return true;
        }
        return false;
    }
}
