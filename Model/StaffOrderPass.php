<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Model;

/**
 * Verifier for the short-lived "pass" the idea89 API mints for a team member
 * who opens an order from the Inbox (docs/live-chat/staff-order-endpoint.md).
 *
 * Format is the one Controller\Customer\Me mints for identity tokens:
 * `<payloadB64>.<macB64>`, both base64url without padding, where
 * macB64 = base64url(HMAC-SHA256(payloadB64, signing secret)).
 *
 * verify() answers only "valid or not": every failure returns null so the
 * caller cannot tell a prober which check failed.
 */
class StaffOrderPass
{
    public const AUDIENCE = 'staff_order';
    public const VERSION = 1;
    public const MAX_LIFETIME_SECONDS = 300;
    private const MAX_PASS_LENGTH = 2048;
    private const MAX_ORDER_REF_LENGTH = 32;
    private const HASH_RE = '/^[0-9a-f]{64}$/';

    /**
     * @return array{order_ref:string,email_hash:?string,ship_hash:?string,member:string}|null
     */
    public function verify(string $pass, string $signingSecret, string $apiKey, int $now): ?array
    {
        if ($signingSecret === '' || $apiKey === '' || $pass === '' || strlen($pass) > self::MAX_PASS_LENGTH) {
            return null;
        }

        $parts = explode('.', $pass);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$payloadB64, $macB64] = $parts;

        $expected = self::base64UrlEncode(hash_hmac('sha256', $payloadB64, $signingSecret, true));
        if (!hash_equals($expected, $macB64)) {
            return null;
        }

        $json = self::base64UrlDecode($payloadB64);
        if ($json === null) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || array_is_list($payload)) {
            return null;
        }

        if (($payload['v'] ?? null) !== self::VERSION
            || ($payload['aud'] ?? null) !== self::AUDIENCE
            || !is_string($payload['store_ref'] ?? null)
            || !hash_equals($apiKey, $payload['store_ref'])
        ) {
            return null;
        }

        $iat = $payload['iat'] ?? null;
        $exp = $payload['exp'] ?? null;
        if (!is_int($iat) || !is_int($exp) || $exp <= $now || $exp - $iat > self::MAX_LIFETIME_SECONDS) {
            return null;
        }

        $orderRef = $payload['order_ref'] ?? null;
        if (!is_string($orderRef) || $orderRef === '' || strlen($orderRef) > self::MAX_ORDER_REF_LENGTH) {
            return null;
        }

        $emailHash = self::optionalHash($payload['email_hash'] ?? null, $ok1);
        $shipHash = self::optionalHash($payload['ship_hash'] ?? null, $ok2);
        if (!$ok1 || !$ok2) {
            return null;
        }

        $member = $payload['member'] ?? '';
        $member = is_string($member) ? substr(preg_replace('/[^A-Za-z0-9_\-:.]/', '', $member) ?? '', 0, 64) : '';

        return [
            'order_ref' => $orderRef,
            'email_hash' => $emailHash,
            'ship_hash' => $shipHash,
            'member' => $member,
        ];
    }

    /**
     * Null stays null; anything else must be a 64-char hex digest.
     */
    private static function optionalHash(mixed $value, ?bool &$ok): ?string
    {
        $ok = true;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match(self::HASH_RE, strtolower($value))) {
            $ok = false;
            return null;
        }
        return strtolower($value);
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $b64): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $b64)) {
            return null;
        }
        $padded = strtr($b64, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }
}
