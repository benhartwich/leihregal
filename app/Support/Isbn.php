<?php

namespace App\Support;

/**
 * Prüft ISBN und bringt sie auf die 13-stellige Form.
 */
final class Isbn
{
    /**
     * Liefert die ISBN-13 ohne Trennzeichen oder null, wenn die Eingabe keine
     * gültige ISBN ist.
     *
     * Die Prüfziffer wird bewusst nachgerechnet: Von einem Foto gelesene
     * Nummern enthalten Lesefehler, und Tabellenprogramme verstümmeln lange
     * Zahlen gern zu „9,78347E+12".
     */
    public static function normalisieren(?string $eingabe): ?string
    {
        $isbn = preg_replace('/[\s\-‐-―]+/u', '', strtoupper(trim((string) $eingabe)));

        if (preg_match('/^\d{9}[\dX]$/', $isbn)) {
            $summe = 0;
            for ($i = 0; $i < 10; $i++) {
                $summe += (10 - $i) * ($isbn[$i] === 'X' ? 10 : (int) $isbn[$i]);
            }

            if ($summe % 11 !== 0) {
                return null;
            }

            $rumpf = '978' . substr($isbn, 0, 9);

            return $rumpf . self::pruefziffer13($rumpf);
        }

        if (preg_match('/^97[89]\d{10}$/', $isbn)
            && self::pruefziffer13(substr($isbn, 0, 12)) === (int) $isbn[12]) {
            return $isbn;
        }

        return null;
    }

    /** Zugehörige ISBN-10; nur für Nummern mit Präfix 978 definiert. */
    public static function als10(string $isbn13): ?string
    {
        if (! str_starts_with($isbn13, '978')) {
            return null;
        }

        $rumpf = substr($isbn13, 3, 9);
        $summe = 0;
        for ($i = 0; $i < 9; $i++) {
            $summe += (10 - $i) * (int) $rumpf[$i];
        }
        $ziffer = (11 - $summe % 11) % 11;

        return $rumpf . ($ziffer === 10 ? 'X' : $ziffer);
    }

    private static function pruefziffer13(string $rumpf): int
    {
        $summe = 0;
        for ($i = 0; $i < 12; $i++) {
            $summe += (int) $rumpf[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $summe % 10) % 10;
    }
}
