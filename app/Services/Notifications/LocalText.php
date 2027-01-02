<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Date;

/**
 * Days, numbers and amounts in the language and digits of a message's reader.
 */
final class LocalText
{
    private const string BANGLA_DIGITS = '০১২৩৪৫৬৭৮৯';

    /** A day without the year. */
    public static function day(string $day, string $locale): string
    {
        return self::format($day, $locale, 'OD MMMM');
    }

    /** The month of a day, with the year. */
    public static function month(string $day, string $locale): string
    {
        return self::format($day, $locale, 'MMMM OY');
    }

    /**
     * An amount without its currency, and without .00.
     *
     * @param  numeric-string  $amount
     */
    public static function amount(string $amount, string $locale): string
    {
        return self::digits(str_replace('.00', '', number_format((float) $amount, 2)), $locale);
    }

    public static function number(int $number, string $locale): string
    {
        return self::digits(number_format($number), $locale);
    }

    private static function digits(string $text, string $locale): string
    {
        return $locale === 'bn' ? strtr($text, array_combine(range('0', '9'), mb_str_split(self::BANGLA_DIGITS))) : $text;
    }

    private static function format(string $day, string $locale, string $format): string
    {
        // Not IntlDateFormatter: the image has no Bangla data for it.
        return Date::parse($day)->settings(['locale' => $locale])->isoFormat($format);
    }
}
