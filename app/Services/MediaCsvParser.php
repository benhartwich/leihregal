<?php

namespace App\Services;

use App\Enums\MediaType;
use RuntimeException;

/**
 * Liest Bestandslisten aus CSV-Dateien, wie Excel, LibreOffice und
 * Bibliotheksprogramme sie schreiben.
 */
class MediaCsvParser
{
    public const MAX_ZEILEN = 200;

    /** Erkannte Spaltenüberschriften, klein geschrieben und ohne Sonderzeichen. */
    private const SPALTEN = [
        'title'     => ['titel', 'title', 'name', 'medium', 'bezeichnung'],
        'author'    => ['autor', 'autorin', 'autorautorin', 'autoren', 'author', 'authors', 'verfasser', 'verfasserin'],
        'publisher' => ['verlag', 'publisher', 'herausgeber'],
        'year'      => ['jahr', 'erscheinungsjahr', 'year', 'published'],
        'isbn'      => ['isbn', 'isbn13', 'isbn10', 'ean'],
        'type'      => ['typ', 'art', 'medientyp', 'medienart', 'type'],
        'language'  => ['sprache', 'language'],
        'location'  => ['standort', 'ort', 'regal', 'location'],
        'tags'      => ['schlagwörter', 'schlagworte', 'schlagwort', 'tags', 'themen', 'stichwörter'],
        'summary'   => ['beschreibung', 'zusammenfassung', 'inhalt', 'summary', 'description'],
    ];

    /**
     * @return list<array<string, string>>
     *
     * @throws RuntimeException mit einer Meldung, die direkt angezeigt werden kann
     */
    public function lesen(string $inhalt): array
    {
        $inhalt = $this->nachUtf8($inhalt);

        // Über einen Datenstrom statt zeilenweise: Felder in Anführungszeichen
        // dürfen Zeilenumbrüche enthalten.
        $strom = fopen('php://temp', 'r+');
        fwrite($strom, $inhalt);
        rewind($strom);

        $trenner = $this->trennzeichen(strtok($inhalt, "\r\n") ?: '');
        $kopf    = fgetcsv($strom, null, $trenner, '"', '') ?: [];
        $spalten = $this->zuordnen($kopf);

        if (! in_array('title', $spalten, true) && ! in_array('isbn', $spalten, true)) {
            fclose($strom);

            throw new RuntimeException('In der ersten Zeile fehlt eine Spalte „Titel" oder „ISBN".');
        }

        $zeilen = [];

        while (($felder = fgetcsv($strom, null, $trenner, '"', '')) !== false) {
            $zeile = array_fill_keys(array_keys(self::SPALTEN), '');

            foreach ($spalten as $position => $feld) {
                $zeile[$feld] = trim((string) ($felder[$position] ?? ''));
            }

            if ($zeile['title'] === '' && $zeile['isbn'] === '') {
                continue;
            }

            // Lieber ablehnen als stillschweigend abschneiden.
            if (count($zeilen) >= self::MAX_ZEILEN) {
                fclose($strom);

                throw new RuntimeException('Die Datei enthält mehr als ' . self::MAX_ZEILEN . ' Medien. Bitte auf mehrere Dateien aufteilen.');
            }

            $zeile['type']     = $this->medientyp($zeile['type']);
            $zeile['language'] = $this->sprache($zeile['language']);

            $zeilen[] = $zeile;
        }

        fclose($strom);

        if ($zeilen === []) {
            throw new RuntimeException('Die Datei enthält keine Medien.');
        }

        return $zeilen;
    }

    private function nachUtf8(string $inhalt): string
    {
        if (str_starts_with($inhalt, "\xEF\xBB\xBF")) {
            $inhalt = substr($inhalt, 3);
        } elseif (str_starts_with($inhalt, "\xFF\xFE")) {
            $inhalt = mb_convert_encoding(substr($inhalt, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($inhalt, "\xFE\xFF")) {
            $inhalt = mb_convert_encoding(substr($inhalt, 2), 'UTF-8', 'UTF-16BE');
        }

        // Excel speichert unter Windows ohne Zutun in Windows-1252.
        return mb_check_encoding($inhalt, 'UTF-8')
            ? $inhalt
            : mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
    }

    private function trennzeichen(string $kopfzeile): string
    {
        $haeufigkeit = [];

        foreach ([';', ',', "\t"] as $zeichen) {
            $haeufigkeit[$zeichen] = substr_count($kopfzeile, $zeichen);
        }

        arsort($haeufigkeit);

        return (string) array_key_first($haeufigkeit);
    }

    /** @return array<int, string> Spaltenposition => Feldname */
    private function zuordnen(array $kopf): array
    {
        $ergebnis = [];

        foreach ($kopf as $position => $name) {
            $name = preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower((string) $name));

            foreach (self::SPALTEN as $feld => $namen) {
                if (in_array($name, $namen, true) && ! in_array($feld, $ergebnis, true)) {
                    $ergebnis[$position] = $feld;
                }
            }
        }

        return $ergebnis;
    }

    private function medientyp(string $wert): string
    {
        $wert = mb_strtolower($wert);

        foreach (MediaType::cases() as $typ) {
            if ($wert === $typ->value || $wert === mb_strtolower($typ->label())) {
                return $typ->value;
            }
        }

        return MediaType::Buch->value;
    }

    private function sprache(string $wert): string
    {
        $wert = mb_strtolower($wert);

        return match (true) {
            $wert === '', in_array($wert, ['deutsch', 'german', 'ger', 'deu'], true) => 'de',
            in_array($wert, ['englisch', 'english', 'eng'], true)                    => 'en',
            in_array($wert, ['französisch', 'french', 'fre', 'fra'], true)           => 'fr',
            (bool) preg_match('/^[a-z]{2,3}$/', $wert)                               => $wert,
            default                                                                  => 'de',
        };
    }
}
