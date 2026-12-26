<?php

namespace Tests\Feature;

use App\Enums\MediaStatus;
use App\Models\Media;
use App\Models\User;
use App\Services\CoverImageService;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Mehrere Exemplare desselben Titels teilen sich ISBN und Cover.
 */
class ExemplareTest extends TestCase
{
    use RefreshDatabase;

    private const ISBN = '9783499634055';

    private function zweiExemplare(array $mehr = []): array
    {
        return [
            Media::factory()->create($mehr + ['isbn' => self::ISBN, 'copy_number' => 1]),
            Media::factory()->create($mehr + ['isbn' => self::ISBN, 'copy_number' => 2]),
        ];
    }

    public function test_weitere_exemplare_werden_fortlaufend_nummeriert(): void
    {
        $media = Media::factory()->create(['isbn' => self::ISBN]);
        $media->tags()->create(['tag' => 'Wut']);
        $seite = Volt::actingAs(User::factory()->kurator()->create());

        $seite->test('pages.media.show', ['media' => $media])->call('addCopy');
        $seite->test('pages.media.show', ['media' => $media->fresh()])->call('addCopy');

        $alle = Media::where('isbn', self::ISBN)->orderBy('copy_number')->get();
        $this->assertSame([1, 2, 3], $alle->map(fn ($m) => (int) $m->copy_number)->all());
        $this->assertCount(3, $alle->pluck('internal_code')->unique());
        $this->assertSame(['Wut'], $alle->last()->tagList());

        $seite->test('pages.media.show', ['media' => $alle->last()])->assertSee('Nr. 3 (3 insgesamt)');
    }

    public function test_exemplar_laesst_sich_bearbeiten(): void
    {
        [, $zwei] = $this->zweiExemplare();

        Volt::actingAs(User::factory()->kurator()->create())
            ->test('pages.media.edit', ['media' => $zwei])
            ->set('title', 'Neuer Titel')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Neuer Titel', $zwei->fresh()->title);
    }

    public function test_fremde_isbn_wird_beim_bearbeiten_weiterhin_abgelehnt(): void
    {
        $this->zweiExemplare();
        $anderes = Media::factory()->create(['isbn' => '9780306406157']);

        Volt::actingAs(User::factory()->kurator()->create())
            ->test('pages.media.edit', ['media' => $anderes])
            ->set('isbn', self::ISBN)
            ->call('save')
            ->assertHasErrors('isbn');
    }

    public function test_isbn_scan_bevorzugt_das_selbst_ausgeliehene_exemplar(): void
    {
        [$eins, $zwei] = $this->zweiExemplare();
        $ausleiher = User::factory()->create();
        $dienst    = app(LoanService::class);
        $dienst->borrow($eins, $ausleiher);

        $this->assertSame($eins->id, $dienst->findMediaByCode(self::ISBN, $ausleiher)->id);
        $this->assertSame($zwei->id, $dienst->findMediaByCode(self::ISBN, User::factory()->create())->id);
    }

    public function test_isbn_scan_meidet_ausgemusterte_exemplare(): void
    {
        [$eins, $zwei] = $this->zweiExemplare();
        $eins->update(['status' => MediaStatus::Ausgemustert]);
        $zwei->update(['status' => MediaStatus::Ausgeliehen]);

        $this->assertSame($zwei->id, app(LoanService::class)->findMediaByCode(self::ISBN)->id);
    }

    public function test_neues_cover_loescht_das_der_anderen_exemplare_nicht(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('covers/alt.jpg', 'x');
        [$eins, $zwei] = $this->zweiExemplare(['cover_path' => 'covers/alt.jpg']);
        $dienst = app(CoverImageService::class);
        $bild   = UploadedFile::fake()->image('neu.jpg');

        $eins->update(['cover_path' => $dienst->storeFromUpload($bild, 'covers/alt.jpg')]);
        Storage::disk('public')->assertExists('covers/alt.jpg');

        $zwei->update(['cover_path' => $dienst->storeFromUpload($bild, 'covers/alt.jpg')]);
        Storage::disk('public')->assertMissing('covers/alt.jpg');
    }
}
