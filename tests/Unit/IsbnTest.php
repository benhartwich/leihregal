<?php

namespace Tests\Unit;

use App\Support\Isbn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IsbnTest extends TestCase
{
    #[DataProvider('eingaben')]
    public function test_normalisieren(?string $eingabe, ?string $erwartet): void
    {
        $this->assertSame($erwartet, Isbn::normalisieren($eingabe));
    }

    public static function eingaben(): array
    {
        return [
            'ISBN-13'               => ['9783499634055', '9783499634055'],
            'mit Trennstrichen'     => ['978-3-499-63405-5', '9783499634055'],
            'mit Halbgeviertstrich' => ['978–3–499–63405–5', '9783499634055'],
            'ISBN-10'               => ['3-499-63405-5', null],
            'ISBN-10 gültig'        => ['0-306-40615-2', '9780306406157'],
            'ISBN-10 mit X'         => ['0-8044-2957-X', '9780804429573'],
            'falsche Prüfziffer'    => ['9783499634056', null],
            'andere EAN'            => ['4061459360813', null],
            'von Excel verstümmelt' => ['9,78347E+12', null],
            'leer'                  => ['', null],
            'null'                  => [null, null],
        ];
    }

    public function test_als10_ist_die_umkehrung(): void
    {
        $this->assertSame('0306406152', Isbn::als10('9780306406157'));
        $this->assertSame('080442957X', Isbn::als10('9780804429573'));
        $this->assertNull(Isbn::als10('9791032300824'));
    }
}
