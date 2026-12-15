<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class SignedTokens
{
    public const string PURPOSE = 'cwa-two-factor-token';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $secret, private ClockInterface $clock)
    {
        $this->key = DerivedKey::from($secret, self::PURPOSE);
    }

    /**
     * @param array<string, scalar> $claims
     */
    public function issue(string $purpose, string $subject, int $lifetime, array $claims = []): string
    {
        $now = $this->clock->now();
        $payload = self::encode((string) json_encode([
            'p' => $purpose,
            'sub' => $subject,
            'iat' => (int) $now->format('Uv'),
            'exp' => $now->getTimestamp() + $lifetime,
            'n' => bin2hex(random_bytes(16)),
            'c' => $claims,
        ], \JSON_THROW_ON_ERROR));

        return $payload . '.' . self::encode($this->sign($payload));
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    public function read(string $purpose, mixed $token): ?array
    {
        if (!\is_string($token) || 1 !== substr_count($token, '.')) {
            return null;
        }
        [$payload, $signature] = explode('.', $token);
        if (!hash_equals(self::encode($this->sign($payload)), $signature)) {
            return null;
        }
        $data = json_decode(self::decode($payload), true);
        if (!\is_array($data) || ($data['p'] ?? null) !== $purpose || !\is_string($data['sub'] ?? null) || !\is_int($data['iat'] ?? null) || !\is_int($data['exp'] ?? null) || !\is_string($data['n'] ?? null) || !\is_array($data['c'] ?? null)) {
            return null;
        }
        if ($data['exp'] <= $this->clock->now()->getTimestamp()) {
            return null;
        }

        return ['sub' => $data['sub'], 'iat' => $data['iat'], 'exp' => $data['exp'], 'n' => $data['n'], 'c' => $data['c']];
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->key, true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
