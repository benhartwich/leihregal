<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use App\Services\CoverImageService;
use App\Services\GoogleBooksService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Bestandsaufnahme per Regalfoto und CSV.
 */
class BestandsaufnahmeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.anthropic.key', 'test-schluessel');
        Http::preventStrayRequests();
        Storage::fake('public');
    }

    private function seite()
    {
        return Volt::actingAs(User::factory()->kurator()->create())->test('pages.media.import');
    }

    private function csv(string $inhalt): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bestand.csv', $inhalt);
    }

    /** Antwort mit vorangestelltem Denkblock, wie sie aktuelle Modelle liefern. */
    private function kiAntwort(array $medien, string $ende = 'end_turn'): array
    {
        return [
            'stop_reason' => $ende,
            'content'     => [
                ['type' => 'thinking', 'thinking' => ''],
                ['type' => 'text', 'text' => json_encode(['medien' => $medien])],
            ],
        ];
    }

    private function medium(string $titel, array $mehr = []): array
    {
        return $mehr + ['titel' => $titel, 'autor' => '', 'verlag' => '', 'art' => 'buch', 'unsicher' => false];
    }

    public function test_nur_fuer_kuratoren(): void
    {
        $this->actingAs(User::factory()->create())->get('/medien/import')->assertForbidden();
        $this->actingAs(User::factory()->kurator()->create())->get('/medien/import')->assertOk();

        Volt::actingAs(User::factory()->create())->test('pages.media.import')->assertForbidden();
    }

    public function test_foto_liefert_vorschlaege_und_legt_nichts_an(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->kiAntwort([
            $this->medium('Wut im Bauch', ['autor' => 'Anna Beispiel']),
            $this->medium('Kaum zu les', ['unsicher' => true]),
            $this->medium('  '),
        ]))]);

        $seite = $this->seite()
            ->set('foto', UploadedFile::fake()->image('regal.jpg', 4000, 1000))
            ->call('fotoAuswerten')
            ->assertSet('fehler', null)
            ->assertSet('foto', null);

        $kandidaten = array_values($seite->get('kandidaten'));

        $this->assertCount(2, $kandidaten);
        $this->assertTrue($kandidaten[0]['auswahl']);
        $this->assertFalse($kandidaten[1]['auswahl'], 'Unsicheres darf nicht vorausgewählt sein.');
        $this->assertSame(0, Media::count());

        Http::assertSent(function ($request) {
            $bild = base64_decode($request['messages'][0]['content'][0]['source']['data']);

            return $request['model'] === config('services.anthropic.vision_model')
                && getimagesizefromstring($bild)[0] === 2576;
        });
    }

    public function test_abgeschnittene_antwort_wird_gemeldet(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->kiAntwort([], 'max_tokens'))]);

        $seite = $this->seite()->set('foto', UploadedFile::fake()->image('regal.jpg'))->call('fotoAuswerten');

        $this->assertStringContainsString('zu viele Medien', $seite->get('fehler'));
    }

    public function test_api_fehler_wird_gemeldet(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'kaputt'], 500)]);

        $seite = $this->seite()->set('foto', UploadedFile::fake()->image('regal.jpg'))->call('fotoAuswerten');

        $this->assertNotNull($seite->get('fehler'));
        $this->assertSame([], $seite->get('kandidaten'));
    }

    public function test_ohne_schluessel_bleibt_der_csv_import(): void
    {
        config()->set('services.anthropic.key', null);

        $this->seite()
            ->assertSee('Nicht verfügbar')
            ->set('csv', $this->csv("Titel\nEin Buch\n"))
            ->call('csvEinlesen')
            ->call('legeNaechstesAn');

        $this->assertDatabaseHas('media', ['title' => 'Ein Buch', 'type' => 'buch']);
        Http::assertNothingSent();
    }

    public function test_csv_anlegen_mit_standort_und_schlagwoertern(): void
    {
        $seite = $this->seite()
            ->set('csv', $this->csv("Titel;ISBN;Standort;Schlagwörter\nEins;978-3-499-63405-5;Regal A;Wut, wut, Angst\nZwei;;;\n"))
            ->call('csvEinlesen')
            ->set('standort', 'Büro')
            ->call('legeNaechstesAn')
            ->assertReturned(true)
            ->call('legeNaechstesAn')
            ->assertReturned(false)
            ->assertSet('angelegt', 2)
            ->assertSet('kandidaten', []);

        $eins = Media::where('title', 'Eins')->firstOrFail();
        $this->assertSame('9783499634055', $eins->isbn);
        $this->assertSame('Regal A', $eins->location);
        $this->assertEqualsCanonicalizing(['Wut', 'Angst'], $eins->tagList());
        $this->assertSame('Büro', Media::where('title', 'Zwei')->value('location'));
    }

    public function test_vorhandenes_wird_erkannt_und_nicht_vorausgewaehlt(): void
    {
        Media::factory()->create(['title' => 'Anders geschrieben', 'isbn' => '978-0-306-40615-7']);
        Media::factory()->create(['title' => 'Ohne Nummer', 'author' => null, 'isbn' => null]);

        $seite = $this->seite()
            ->set('csv', $this->csv("Titel;ISBN\nA;0306406152\nohne nummer;\nNeu;\n"))
            ->call('csvEinlesen');

        $this->assertSame([false, false, true], array_column(array_values($seite->get('kandidaten')), 'auswahl'));
    }

    public function test_gleiche_isbn_wird_auch_auf_wunsch_nicht_doppelt_angelegt(): void
    {
        Media::factory()->create(['isbn' => '9783499634055']);

        $seite = $this->seite()
            ->set('csv', $this->csv("Titel;ISBN\nA;9783499634055\n"))
            ->call('csvEinlesen');
        $id = array_key_first($seite->get('kandidaten'));

        $seite->set("kandidaten.{$id}.auswahl", true)->call('legeNaechstesAn')->assertReturned(false);

        $this->assertSame(1, Media::count());
        $this->assertStringContainsString('schon im Bestand', $seite->get('stand')[$id]['meldung']);
    }

    public function test_gleicher_titel_laesst_sich_bewusst_anlegen(): void
    {
        Media::factory()->create(['title' => 'Gefühle', 'author' => null, 'isbn' => null]);

        $seite = $this->seite()->set('csv', $this->csv("Titel\nGefühle\n"))->call('csvEinlesen');
        $id    = array_key_first($seite->get('kandidaten'));

        $seite->set("kandidaten.{$id}.auswahl", true)->call('legeNaechstesAn');

        $this->assertSame(2, Media::where('title', 'Gefühle')->count());
    }

    public function test_ungueltige_zeile_haelt_die_uebrigen_nicht_auf(): void
    {
        $seite = $this->seite()
            ->set('csv', $this->csv("Titel;Jahr\nA;99999\nB;2020\n"))
            ->call('csvEinlesen')
            ->call('legeNaechstesAn')->assertReturned(true)
            ->call('legeNaechstesAn')->assertReturned(false);

        $this->assertSame(['B'], Media::pluck('title')->all());
        $this->assertCount(1, $seite->get('kandidaten'));
    }

    public function test_nachschlagen_fuellt_luecken_und_laesst_eigene_angaben_stehen(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['items' => [
            ['volumeInfo' => ['title' => 'Etwas ganz anderes']],
            ['volumeInfo' => [
                'title'               => 'Wut im Bauch',
                'authors'             => ['Anna Beispiel'],
                'publisher'           => 'Google-Verlag',
                'publishedDate'       => '2019-03',
                'industryIdentifiers' => [['type' => 'ISBN_10', 'identifier' => '0306406152']],
                'imageLinks'          => ['thumbnail' => 'http://books.google.com/cover.jpg'],
            ]],
        ]])]);
        $this->mock(CoverImageService::class)
            ->shouldReceive('storeFromUrl')->once()->with('https://books.google.com/cover.jpg')->andReturn('covers/x.jpg');

        $this->seite()
            ->set('csv', $this->csv("Titel;Autor;Verlag\nWut im Bauch;Beispiel;Eigener Verlag\n"))
            ->call('csvEinlesen')
            ->call('ergaenzeNaechstes')->assertReturned(false)
            ->call('legeNaechstesAn');

        $media = Media::sole();
        $this->assertSame('9780306406157', $media->isbn);
        $this->assertSame('Eigener Verlag', $media->publisher);
        $this->assertSame(2019, $media->year);
        $this->assertSame('covers/x.jpg', $media->cover_path);
    }

    public function test_titelsuche_verwirft_unpassende_treffer(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['items' => [
            ['volumeInfo' => ['title' => 'Wut', 'authors' => ['Falsche Person']]],
            ['volumeInfo' => ['title' => 'Kochen für Anfänger', 'authors' => ['Anna Beispiel']]],
        ]])]);

        $this->assertNull(app(GoogleBooksService::class)->sucheTitel('Wut', 'Anna Beispiel'));
    }

    /** Die Cover-Adresse ruft der Server ab – sie darf nicht vom Browser kommen. */
    public function test_cover_adresse_ist_vor_aenderung_geschuetzt(): void
    {
        $seite = $this->seite()->set('csv', $this->csv("Titel\nA\n"))->call('csvEinlesen');
        $id    = array_key_first($seite->get('kandidaten'));

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $seite->set("stand.{$id}.cover", '/etc/passwd');
    }
}
