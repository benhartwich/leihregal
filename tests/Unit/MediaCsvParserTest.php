<?php

namespace Tests\Unit;

use App\Services\MediaCsvParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MediaCsvParserTest extends TestCase
{
    private function lesen(string $inhalt): array
    {
        return (new MediaCsvParser)->lesen($inhalt);
    }

    public function test_deutsche_excel_datei_in_windows_kodierung(): void
    {
        $csv = mb_convert_encoding("Titel;Autor/in;Medientyp;Schlagwörter\r\nGefühle zeigen;Jörg Müller;Gefühlskarten;Wut, Angst\r\n", 'Windows-1252', 'UTF-8');

        $zeile = $this->lesen($csv)[0];

        $this->assertSame('Gefühle zeigen', $zeile['title']);
        $this->assertSame('Jörg Müller', $zeile['author']);
        $this->assertSame('gefuehlskarten', $zeile['type']);
        $this->assertSame('Wut, Angst', $zeile['tags']);
    }

    public function test_utf8_mit_bom_komma_und_umbruch_im_feld(): void
    {
        $zeilen = $this->lesen("\xEF\xBB\xBFTitle,Author,Description,Language\n\"Eins, zwei\",A,\"Zeile 1\nZeile 2\",English\nDrei,B,,\n");

        $this->assertCount(2, $zeilen);
        $this->assertSame('Eins, zwei', $zeilen[0]['title']);
        $this->assertSame("Zeile 1\nZeile 2", $zeilen[0]['summary']);
        $this->assertSame('en', $zeilen[0]['language']);
        $this->assertSame('de', $zeilen[1]['language']);
    }

    public function test_utf16_mit_tabulator(): void
    {
        $zeilen = $this->lesen("\xFF\xFE" . mb_convert_encoding("Titel\tJahr\nBären\t2020\n", 'UTF-16LE', 'UTF-8'));

        $this->assertSame('Bären', $zeilen[0]['title']);
        $this->assertSame('2020', $zeilen[0]['year']);
    }

    public function test_nur_isbn_genuegt_und_leere_zeilen_entfallen(): void
    {
        $this->assertCount(2, $this->lesen("ISBN\n9783499634055\n\n9780306406157\n"));
    }

    public function test_ohne_titel_und_isbn_spalte_wird_abgelehnt(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Spalte');
        $this->lesen("Autor;Verlag\nA;B\n");
    }

    public function test_zu_viele_zeilen_werden_abgelehnt_statt_abgeschnitten(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mehr als');
        $this->lesen("Titel\n" . implode("\n", array_map(fn ($i) => "Buch $i", range(1, MediaCsvParser::MAX_ZEILEN + 1))));
    }
}
