<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Domain;

use App\Models\Setting;
use App\Plugins\DTO\Money;

final class Support
{
    public static function siteCurrency(): string
    {
        $raw = strtoupper(trim((string)(new Setting())->get('currency', 'USD')));
        return preg_match('/^[A-Z]{3}$/', $raw) === 1 ? $raw : 'USD';
    }

    public static function siteName(): string
    {
        $name = trim((string)(new Setting())->get('site_name', 'SHOPAGG Store'));
        return $name !== '' ? $name : 'SHOPAGG Store';
    }

    public static function parseMinorAmount(mixed $decimal): int
    {
        $clean = str_replace([',', ' '], '', trim((string)$decimal));
        if ($clean === '' || !is_numeric($clean)) {
            return 0;
        }
        return max(0, (int)round(((float)$clean) * 100));
    }

    public static function formatMoney(int $minorAmount, string $currency = 'USD'): string
    {
        $currency = strtoupper($currency ?: 'USD');
        $symbol = match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'CNY', 'JPY' => '¥',
            default => $currency . ' ',
        };
        return $symbol . number_format($minorAmount / 100, 2, '.', ',');
    }

    public static function money(int $minorAmount, string $currency = 'USD'): Money
    {
        return new Money($minorAmount, strtoupper($currency ?: 'USD'));
    }

    public static function escapeCsvCell(mixed $value): string
    {
        $text = (string)($value ?? '');
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }
        return $text;
    }

    public static function nowIso(): string
    {
        return gmdate('c');
    }

    public static function generateOrderNumber(string $prefix): string
    {
        $cleanPrefix = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $prefix) ?: 'SO');
        return $cleanPrefix . gmdate('Ymd') . strtoupper(bin2hex(random_bytes(3)));
    }
}
