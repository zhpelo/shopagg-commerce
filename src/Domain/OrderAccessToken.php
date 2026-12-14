<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Domain;

final class OrderAccessToken
{
    public static function generate(): array
    {
        $plain = bin2hex(random_bytes(24));
        return [
            'plain' => $plain,
            'hash' => hash('sha256', $plain),
        ];
    }

    public static function verify(string $plain, string $storedHash): bool
    {
        if ($plain === '' || $storedHash === '') {
            return false;
        }
        return hash_equals($storedHash, hash('sha256', $plain));
    }
}
