<?php

namespace Tests\Feature;

use App\Models\Loan;
use App\Models\Media;
use App\Models\MediaReview;
use App\Models\User;
use App\Services\LoanService;
use App\Services\QuarterlyReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Bewertung bei der Rückgabe: Daumen an der Ausleihe, Sterne an der Rezension.
 */
class RueckgabeBewertungTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->user = User::factory()->create();
        $this->loan = app(LoanService::class)->borrow(Media::factory()->create(), $this->user);
    }

    private function seite(?User $user = null)
    {
        return Volt::actingAs($user ?? $this->user)->test('pages.loans.return', ['loan' => $this->loan]);
    }

    private function rezension(array $werte): void
    {
        MediaReview::create($werte + ['media_id' => $this->loan->media_id, 'user_id' => $this->user->id]);
    }

    public function test_daumen_allein_erzeugt_keine_oeffentliche_rezension(): void
    {
        $this->seite()->set('rating', 0)->call('returnNow');

        $this->assertSame(0, (int) $this->loan->fresh()->rating);
        $this->assertNotNull($this->loan->fresh()->rating);
        $this->assertSame(0, MediaReview::count());
    }

    public function test_text_wird_zur_rezension(): void
    {
        $this->seite()->set('rating', 1)->set('reviewText', 'Sehr hilfreich.')->call('returnNow');

        $this->assertDatabaseHas('media_reviews', ['rating' => 5, 'review' => 'Sehr hilfreich.', 'user_id' => $this->user->id]);
    }

    public function test_ohne_bewertung_speichert_keine(): void
    {
        $this->seite()->set('rating', 1)->set('comment', 'x')->set('reviewText', 'y')->call('skip');

        $loan = $this->loan->fresh();
        $this->assertNotNull($loan->returned_at);
        $this->assertNull($loan->rating);
        $this->assertNull($loan->rating_comment);
        $this->assertSame(0, MediaReview::count());
    }

    public function test_rueckgabe_ohne_daumen_laesst_fruehere_sterne_stehen(): void
    {
        $this->rezension(['rating' => 4, 'review' => 'Gut.']);

        $this->seite()->call('returnNow');

        $this->assertSame(4, (int) MediaReview::sole()->rating);
    }

    public function test_passender_daumen_behaelt_sterne_gegenteiliger_aendert_sie(): void
    {
        $this->rezension(['rating' => 4, 'review' => 'Gut.']);
        $this->seite()->set('rating', 1)->call('returnNow');
        $this->assertSame(4, (int) MediaReview::sole()->rating);

        $this->loan = app(LoanService::class)->borrow($this->loan->media->fresh(), $this->user);
        $this->seite()->set('rating', 0)->call('returnNow');
        $this->assertSame(2, (int) MediaReview::sole()->rating);
        $this->assertSame('Gut.', MediaReview::sole()->review);
    }

    public function test_kurator_bewertet_nicht_im_namen_anderer(): void
    {
        $this->seite(User::factory()->kurator()->create())
            ->assertDontSee('Wie war das Medium?')
            ->set('rating', 1)->set('reviewText', 'Fremd')
            ->call('returnNow');

        $this->assertNotNull($this->loan->fresh()->returned_at);
        $this->assertNull($this->loan->fresh()->rating);
        $this->assertSame(0, MediaReview::count());
    }

    public function test_quartalsbericht_zaehlt_daumen_und_sterne_einmal(): void
    {
        $dienst = app(LoanService::class);
        $dienst->returnMedia($this->loan, rating: 1);
        $this->rezension(['rating' => 5]);
        MediaReview::create(['media_id' => Media::factory()->create()->id, 'user_id' => $this->user->id, 'rating' => 1]);
        $dienst->returnMedia($dienst->borrow(Media::factory()->create(), $this->user), rating: 0);

        $methode = new \ReflectionMethod(QuarterlyReportService::class, 'bewertungskennzahlen');
        $zahlen  = $methode->invoke(app(QuarterlyReportService::class), now()->toImmutable()->subHour(), now()->toImmutable()->addHour());

        $this->assertSame(['gesamt' => 3, 'positiv' => 1, 'negativ' => 2], $zahlen);
    }
}
