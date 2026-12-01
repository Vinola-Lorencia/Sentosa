<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Price fields are shown as "1.500.000" (Indonesian thousand separators,
 * comma before decimals). The browser normally submits a plain number, but
 * if JavaScript failed the formatted text arrives instead; turn it back into
 * a number before validation. Plain numbers ("1500000", "1666.67") are left
 * untouched, so a dot followed by 1–2 digits is still a decimal point.
 * Same rules as resources/js/rupiah.js.
 */
class NormalizeRupiahInput extends TransformsRequest
{
    /**
     * Request keys holding prices; "price" also covers the "price.N" rows.
     *
     * @var list<string>
     */
    public const PRICE_FIELDS = [
        'price',
        'default_buy_price',
        'sale_price',
        'shipping_cost',
        'amount',
    ];

    /**
     * @param  string  $key
     * @param  mixed  $value
     */
    protected function transform($key, $value): mixed
    {
        if (! is_string($value) || ! in_array(explode('.', $key)[0], self::PRICE_FIELDS, true)) {
            return $value;
        }

        return self::normalize($value);
    }

    /**
     * "1.500.000" -> "1500000", "1.666,67" -> "1666.67", "Rp 25.000" -> "25000".
     * Anything else is returned as typed so validation can reject it.
     */
    public static function normalize(string $value): string
    {
        $text = preg_replace(['/^\s*Rp\.?\s*/i', '/\s+/'], '', $value);

        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $text) === 1) {
            return str_replace(['.', ','], ['', '.'], $text);
        }

        if (preg_match('/^-?\d+,\d+$/', $text) === 1) {
            return str_replace(',', '.', $text);
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $text) === 1 ? $text : $value;
    }
}
