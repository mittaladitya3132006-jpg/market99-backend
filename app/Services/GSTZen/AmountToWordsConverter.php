<?php

namespace App\Services\GSTZen;

class AmountToWordsConverter
{
    protected static array $ones = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen',
        'Eighteen', 'Nineteen',
    ];

    protected static array $tens = [
        '', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety',
    ];

    /**
     * Convert a numeric amount into Indian-format words, e.g.
     * 10000 -> "Ten Thousand Rupees Only"
     * 6400.50 -> "Six Thousand Four Hundred Rupees And Fifty Paise Only"
     */
    public static function convert(float $amount): string
    {
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);

        $words = trim(self::convertNumber($rupees)) . ' Rupees';

        if ($paise > 0) {
            $words .= ' And ' . trim(self::convertNumber($paise)) . ' Paise';
        }

        return $words . ' Only';
    }

    protected static function convertNumber(int $number): string
    {
        if ($number === 0) {
            return 'Zero';
        }

        $words = '';

        // Indian numbering: crore, lakh, thousand, hundred
        $crore = intdiv($number, 10000000);
        $number %= 10000000;
        $lakh = intdiv($number, 100000);
        $number %= 100000;
        $thousand = intdiv($number, 1000);
        $number %= 1000;
        $hundred = intdiv($number, 100);
        $remainder = $number % 100;

        if ($crore > 0) {
            $words .= self::convertBelowHundred($crore) . ' Crore ';
        }
        if ($lakh > 0) {
            $words .= self::convertBelowHundred($lakh) . ' Lakh ';
        }
        if ($thousand > 0) {
            $words .= self::convertBelowHundred($thousand) . ' Thousand ';
        }
        if ($hundred > 0) {
            $words .= self::$ones[$hundred] . ' Hundred ';
        }
        if ($remainder > 0) {
            $words .= self::convertBelowHundred($remainder);
        }

        return $words;
    }

    protected static function convertBelowHundred(int $number): string
    {
        if ($number < 20) {
            return self::$ones[$number];
        }

        $tenPart = intdiv($number, 10);
        $onePart = $number % 10;

        return trim(self::$tens[$tenPart] . ' ' . self::$ones[$onePart]);
    }
}