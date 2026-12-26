<?php

namespace App\Services;

use App\Enums\MediaStatus;
use App\Models\Media;
use App\Models\MediaTag;
use App\Models\User;
use App\Support\Isbn;
use Illuminate\Support\Facades\DB;

/**
 * Gemeinsamer Unterbau für Regalfoto und CSV-Import: Dubletten erkennen,
 * Titeldaten nachschlagen, Medien anlegen.
 */
class MediaImportService
{
    public function __construct(
        private GoogleBooksService $buecher,
        private CoverImageService $cover,
        private MediaAiService $ki,
    ) {
    }

    /**
     * Sucht ein bereits erfasstes Medium. Die ISBN entscheidet; der Titel wird
     * nur verglichen, wenn nicht beide Seiten eine ISBN haben – sonst gälten
     * verschiedene Ausgaben als dasselbe Medium.
     */
    public function findeDublette(array $daten): ?Media
    {
        $isbn = Isbn::normalisieren($daten['isbn'] ?? null);

        if ($isbn) {
            $treffer = Media::whereIn(
                DB::raw("REPLACE(REPLACE(isbn, '-', ''), ' ', '')"),
                array_filter([$isbn, Isbn::als10($isbn)]),
            )->first();

            if ($treffer) {
                return $treffer;
            }
        }

        $titel = trim((string) ($daten['title'] ?? ''));

        if ($titel === '') {
            return null;
        }

        $autor = trim((string) ($daten['author'] ?? ''));

        return Media::where('title', $titel)
            ->when($isbn, fn ($q) => $q->whereNull('isbn'))
            ->when($autor !== '', fn ($q) => $q->where(
                fn ($q) => $q->where('author', $autor)->orWhereNull('author')
            ))
            ->first();
    }

    /**
     * Schlägt Titeldaten nach: über die ISBN, sonst über Titel und Autor/in.
     */
    public function nachschlagen(array $daten): ?array
    {
        if ($isbn = Isbn::normalisieren($daten['isbn'] ?? null)) {
            $treffer = $this->buecher->lookupIsbn($isbn);

            return $treffer && $treffer['title'] ? $treffer + ['isbn' => $isbn] : null;
        }

        return trim((string) ($daten['title'] ?? '')) === ''
            ? null
            : $this->buecher->sucheTitel($daten['title'], $daten['author'] ?? null);
    }

    /**
     * Legt ein Medium an. Erwartet geprüfte Daten.
     *
     * Embeddings entstehen hier nicht: Der nächtliche Lauf von
     * media:backfill-embeddings holt sie gesammelt nach.
     */
    public function anlegen(array $daten, User $user, ?string $coverUrl = null, ?string $beschreibung = null, bool $mitKi = false): Media
    {
        $tags    = $this->schlagwoerter($daten['tags'] ?? '');
        $analyse = $mitKi ? ($this->ki->enrichMedia([
            'type'        => $daten['type'],
            'title'       => $daten['title'],
            'author'      => $daten['author'] ?? '',
            'description' => $beschreibung ?: ($daten['summary'] ?? ''),
        ]) ?? []) : [];

        if ($tags === []) {
            $tags = $this->schlagwoerter($analyse['tags'] ?? []);
        }

        $coverPfad = $coverUrl ? $this->cover->storeFromUrl($coverUrl) : null;
        $text      = fn (string $feld) => is_string($analyse[$feld] ?? null) ? $analyse[$feld] : null;

        return DB::transaction(function () use ($daten, $user, $tags, $coverPfad, $text) {
            $media = Media::create([
                'type'               => $daten['type'],
                'title'              => trim($daten['title']),
                'author'             => ($daten['author'] ?? '') ?: null,
                'publisher'          => ($daten['publisher'] ?? '') ?: null,
                'year'               => ($daten['year'] ?? '') ? (int) $daten['year'] : null,
                'isbn'               => Isbn::normalisieren($daten['isbn'] ?? null),
                'language'           => ($daten['language'] ?? '') ?: 'de',
                'status'             => MediaStatus::Verfuegbar,
                'internal_code'      => Media::generateInternalCode(),
                'summary'            => ($daten['summary'] ?? '') ?: $text('summary'),
                'target_group'       => $text('target_group'),
                'age_recommendation' => $text('age_recommendation') ? mb_substr($text('age_recommendation'), 0, 50) : null,
                'practical_use'      => $text('practical_use'),
                'cover_path'         => $coverPfad,
                'location'           => ($daten['location'] ?? '') ?: null,
                'created_by'         => $user->id,
            ]);

            foreach ($tags as $tag) {
                MediaTag::create(['media_id' => $media->id, 'tag' => $tag]);
            }

            return $media;
        });
    }

    /** @return list<string> */
    private function schlagwoerter(array|string $werte): array
    {
        return collect(is_array($werte) ? $werte : preg_split('/[,;|]/', $werte))
            ->filter(fn ($t) => is_string($t))
            ->map(fn ($t) => mb_substr(trim($t), 0, 80))
            ->filter()
            // Die Spalte vergleicht ohne Rücksicht auf Groß- und Kleinschreibung.
            ->unique(fn ($t) => mb_strtolower($t))
            ->values()
            ->all();
    }
}
