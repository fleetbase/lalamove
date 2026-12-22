<?php

namespace Fleetbase\Lalamove\Api;

/**
 * The markets Lalamove's API v3 works in (its `Market` header), with the language quotations are asked in and the
 * country's dialling code, which phone numbers without one are completed with.
 */
final class Markets
{
    public const ALL = [
        'AE' => ['name' => 'United Arab Emirates', 'language' => 'en_AE', 'dial' => '971'],
        'BR' => ['name' => 'Brazil', 'language' => 'pt_BR', 'dial' => '55'],
        'HK' => ['name' => 'Hong Kong', 'language' => 'en_HK', 'dial' => '852'],
        'ID' => ['name' => 'Indonesia', 'language' => 'en_ID', 'dial' => '62'],
        'JP' => ['name' => 'Japan', 'language' => 'ja_JP', 'dial' => '81'],
        'MX' => ['name' => 'Mexico', 'language' => 'es_MX', 'dial' => '52'],
        'MY' => ['name' => 'Malaysia', 'language' => 'en_MY', 'dial' => '60'],
        'PH' => ['name' => 'Philippines', 'language' => 'en_PH', 'dial' => '63'],
        'SA' => ['name' => 'Saudi Arabia', 'language' => 'en_SA', 'dial' => '966'],
        'SG' => ['name' => 'Singapore', 'language' => 'en_SG', 'dial' => '65'],
        'TH' => ['name' => 'Thailand', 'language' => 'en_TH', 'dial' => '66'],
        'TW' => ['name' => 'Taiwan', 'language' => 'zh_TW', 'dial' => '886'],
        'VN' => ['name' => 'Vietnam', 'language' => 'en_VN', 'dial' => '84'],
    ];

    public static function codes(): array
    {
        return array_keys(self::ALL);
    }

    public static function has(?string $code): bool
    {
        return isset(self::ALL[strtoupper((string) $code)]);
    }

    public static function name(string $code): string
    {
        return self::ALL[strtoupper($code)]['name'] ?? strtoupper($code);
    }

    public static function language(string $code): string
    {
        return self::ALL[strtoupper($code)]['language'] ?? 'en_' . strtoupper($code);
    }

    /** value → label, for a select. */
    public static function options(): array
    {
        return array_map(fn (array $market) => $market['name'], self::ALL);
    }

    /**
     * A phone number as Lalamove wants it (E.164: +6591234567), or null when it cannot be made into one. A number
     * without a country code is taken to be the market's; one of another country is not one Lalamove takes.
     */
    public static function phone(?string $number, string $market): ?string
    {
        $number = trim((string) $number);
        $digits = preg_replace('/\D+/', '', $number);
        if ($digits === '') {
            return null;
        }
        $dial = self::ALL[strtoupper($market)]['dial'] ?? '';
        if (str_starts_with($number, '+')) {
            $full = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $full = substr($digits, 2);
        } elseif ($dial !== '' && str_starts_with($digits, $dial) && strlen($digits) > strlen($dial) + 6) {
            $full = $digits;
        } else {
            $full = $dial . ltrim($digits, '0');
        }

        // Lalamove's drivers call numbers of the market only: one of another country is refused when the order is placed
        if ($dial !== '' && !str_starts_with($full, $dial)) {
            return null;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $full) ? '+' . $full : null;
    }
}
