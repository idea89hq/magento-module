<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Test\Unit\Model;

use Idea89\Assistant\Model\StaffOrderPass;
use PHPUnit\Framework\TestCase;

class StaffOrderPassTest extends TestCase
{
    public const SECRET = 'whsec_test_secret';
    public const API_KEY = 'ik_live_store_key';
    public const NOW = 1766400060;

    /**
     * Mint a pass the way the idea89 API does (same format as the identity token).
     *
     * @param array<string, mixed> $override Keys set to null are removed.
     */
    public static function mint(array $override = [], string $secret = self::SECRET): string
    {
        $payload = array_merge([
            'v' => 1,
            'aud' => 'staff_order',
            'store_ref' => self::API_KEY,
            'order_ref' => '100000023',
            'email_hash' => null,
            'ship_hash' => null,
            'member' => 'tm_123',
            'iat' => self::NOW - 10,
            'exp' => self::NOW + 110,
        ], $override);
        $payloadB64 = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $macB64 = rtrim(strtr(base64_encode(hash_hmac('sha256', $payloadB64, $secret, true)), '+/', '-_'), '=');
        return $payloadB64 . '.' . $macB64;
    }

    private function verify(string $pass): ?array
    {
        return (new StaffOrderPass())->verify($pass, self::SECRET, self::API_KEY, self::NOW);
    }

    public function testAGoodPassYieldsTheClaims(): void
    {
        $hash = hash('sha256', 'a@b.co');
        $claims = $this->verify(self::mint(['email_hash' => $hash]));

        $this->assertSame('100000023', $claims['order_ref']);
        $this->assertSame($hash, $claims['email_hash']);
        $this->assertNull($claims['ship_hash']);
        $this->assertSame('tm_123', $claims['member']);
    }

    public function testBadMacIsRejected(): void
    {
        $this->assertNull($this->verify(self::mint([], 'another-secret')));
        $this->assertNull($this->verify(substr(self::mint(), 0, -2) . 'xx'));
    }

    public function testTamperedPayloadIsRejected(): void
    {
        [, $mac] = explode('.', self::mint());
        $forged = rtrim(strtr(base64_encode((string) json_encode(['v' => 1, 'order_ref' => '1'])), '+/', '-_'), '=');
        $this->assertNull($this->verify($forged . '.' . $mac));
    }

    public function testExpiredPassIsRejected(): void
    {
        $this->assertNull($this->verify(self::mint(['iat' => self::NOW - 200, 'exp' => self::NOW - 80])));
        $this->assertNull($this->verify(self::mint(['exp' => self::NOW])));
    }

    public function testLifetimeOverFiveMinutesIsRejected(): void
    {
        $this->assertNull($this->verify(self::mint(['iat' => self::NOW - 10, 'exp' => self::NOW + 291])));
        $this->assertNotNull($this->verify(self::mint(['iat' => self::NOW - 10, 'exp' => self::NOW + 290])));
    }

    public function testWrongAudVersionOrStoreRefIsRejected(): void
    {
        $this->assertNull($this->verify(self::mint(['aud' => 'identity'])));
        $this->assertNull($this->verify(self::mint(['v' => 2])));
        $this->assertNull($this->verify(self::mint(['v' => '1'])));
        $this->assertNull($this->verify(self::mint(['store_ref' => 'someone-elses-key'])));
        $this->assertNull($this->verify(self::mint(['store_ref' => 123])));
    }

    public function testOrderRefMustBeAStringOfOneToThirtyTwoChars(): void
    {
        $this->assertNull($this->verify(self::mint(['order_ref' => ''])));
        $this->assertNull($this->verify(self::mint(['order_ref' => str_repeat('1', 33)])));
        $this->assertNull($this->verify(self::mint(['order_ref' => 100000023])));
        $this->assertNotNull($this->verify(self::mint(['order_ref' => str_repeat('1', 32)])));
    }

    public function testMalformedPassesAreRejected(): void
    {
        foreach (['', 'abc', 'a.b.c', '.', 'a.', '.b', str_repeat('a', 3000) . '.x'] as $pass) {
            $this->assertNull($this->verify($pass), $pass);
        }
    }

    public function testNonObjectPayloadIsRejectedEvenWithAValidMac(): void
    {
        $payloadB64 = rtrim(strtr(base64_encode('[1,2,3]'), '+/', '-_'), '=');
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $payloadB64, self::SECRET, true)), '+/', '-_'), '=');
        $this->assertNull($this->verify($payloadB64 . '.' . $mac));
    }

    public function testMissingSecretOrApiKeyRejectsEverything(): void
    {
        $pass = self::mint();
        $this->assertNull((new StaffOrderPass())->verify($pass, '', self::API_KEY, self::NOW));
        $this->assertNull((new StaffOrderPass())->verify($pass, self::SECRET, '', self::NOW));
    }

    public function testHashClaimsMustBeNullOrSha256Hex(): void
    {
        $this->assertNull($this->verify(self::mint(['email_hash' => 'a@b.co'])));
        $this->assertNull($this->verify(self::mint(['ship_hash' => 5])));
    }
}
