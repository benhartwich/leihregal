<?php

use App\Enums\MediaType;
use App\Models\Location;
use App\Services\MediaCsvParser;
use App\Services\MediaImportService;
use App\Services\ShelfPhotoService;
use App\Support\Isbn;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Bestandsaufnahme: viele Medien auf einmal erfassen, per Regalfoto oder CSV.
 *
 * Beide Wege füllen dieselbe Vorschlagsliste. Nachschlagen und Anlegen laufen
 * Medium für Medium in eigenen Anfragen, die der Browser nacheinander auslöst –
 * eine einzige Anfrage für das ganze Regal liefe in das Zeitlimit.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    public $foto = null;
    public $csv  = null;

    public ?string $fehler   = null;
    public ?string $hinweis  = null;
    public string $standort  = '';
    public bool $mitKi       = false;

    /** Vorschläge, im Browser bearbeitbar. Schlüssel => Felder. */
    public array $kandidaten = [];

    /**
     * Was der Browser nicht verändern darf. Vor allem die Cover-Adresse: Sie
     * wird vom Server abgerufen.
     */
    #[Locked]
    public array $stand = [];

    #[Locked]
    public int $angelegt = 0;

    public function boot(): void
    {
        // Die Rollenprüfung der Route gilt nur für den ersten Aufruf der Seite.
        abort_unless(auth()->user()?->isKurator(), 403);
    }

    public function with(): array
    {
        return [
            'typen'         => MediaType::cases(),
            'standorte'     => Location::ordered()->get(),
            'fotoVerfuegbar' => app(ShelfPhotoService::class)->verfuegbar(),
            'offen'         => count(array_filter($this->stand, fn ($s) => $s['status'] === 'offen')),
            'ausgewaehlt'   => count(array_filter($this->kandidaten, fn ($k) => ! empty($k['auswahl']))),
        ];
    }

    public function fotoAuswerten(): void
    {
        $this->reset('fehler', 'hinweis');

        $this->validate(
            ['foto' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:10240']],
            [
                'foto.required'  => 'Bitte ein Foto auswählen.',
                'foto.mimetypes' => 'Bitte ein Foto im Format JPEG, PNG oder WebP verwenden.',
                'foto.max'       => 'Das Foto darf höchstens 10 MB groß sein.',
            ],
        );

        $bremse = 'regalfoto:' . auth()->id();

        if (RateLimiter::tooManyAttempts($bremse, 10)) {
            $this->fehler = 'Zu viele Fotos in kurzer Zeit. Bitte eine Minute warten.';

            return;
        }

        RateLimiter::hit($bremse, 60);

        try {
            $medien = app(ShelfPhotoService::class)->auswerten($this->foto->get());
        } catch (RuntimeException $e) {
            $this->fehler = $e->getMessage();

            return;
        } finally {
            // Das Foto wird nur zum Auslesen gebraucht.
            $this->foto?->delete();
            $this->foto = null;
        }

        $neu = $this->aufnehmen($medien);

        $this->hinweis = match (true) {
            $medien === [] => 'Auf dem Foto war kein lesbarer Titel zu erkennen. Näher heran und gerade von vorn hilft meist.',
            $neu === 0     => 'Alle erkannten Medien stehen schon in der Liste.',
            default        => "{$neu} Medien erkannt. Bitte prüfen – Sie können weitere Fotos ergänzen.",
        };
    }

    public function csvEinlesen(): void
    {
        $this->reset('fehler', 'hinweis');

        $this->validate(
            ['csv' => ['required', 'file', 'extensions:csv,txt', 'max:2048']],
            [
                'csv.required'   => 'Bitte eine CSV-Datei auswählen.',
                'csv.extensions' => 'Bitte eine CSV-Datei verwenden. Excel: „Speichern unter" → „CSV".',
                'csv.max'        => 'Die Datei darf höchstens 2 MB groß sein.',
            ],
        );

        try {
            $zeilen = app(MediaCsvParser::class)->lesen($this->csv->get());
        } catch (RuntimeException $e) {
            $this->fehler = $e->getMessage();

            return;
        } finally {
            $this->csv?->delete();
            $this->csv = null;
        }

        $neu           = $this->aufnehmen($zeilen);
        $doppelt       = count($zeilen) - $neu;
        $this->hinweis = "{$neu} Medien eingelesen." . ($doppelt ? " {$doppelt} standen doppelt in der Liste und wurden ausgelassen." : '');
    }

    /** Übernimmt Medien in die Vorschlagsliste und gibt die Zahl der neuen zurück. */
    private function aufnehmen(array $medien): int
    {
        $import   = app(MediaImportService::class);
        $kennung  = fn (array $m) => Isbn::normalisieren($m['isbn'] ?? null)
            ?? mb_strtolower(trim($m['title']) . '|' . trim($m['author'] ?? ''));
        $bekannt  = array_flip(array_map($kennung, $this->kandidaten));
        $anzahl   = 0;

        foreach ($medien as $m) {
            if (isset($bekannt[$kennung($m)])) {
                continue;
            }

            if (count($this->kandidaten) >= MediaCsvParser::MAX_ZEILEN) {
                $this->fehler = 'Die Liste ist voll. Bitte erst die ausgewählten Medien anlegen, dann weitermachen.';
                break;
            }

            $bekannt[$kennung($m)] = true;
            $anzahl++;

            $schluessel = 'k' . Str::lower(Str::random(10));
            $dublette   = $import->findeDublette($m);
            $rohIsbn    = trim((string) ($m['isbn'] ?? ''));
            $isbn       = Isbn::normalisieren($rohIsbn);

            $this->kandidaten[$schluessel] = [
                'auswahl'   => ! $dublette && empty($m['unsicher']),
                'type'      => $m['type'] ?? 'buch',
                'title'     => $m['title'] ?? '',
                'author'    => $m['author'] ?? '',
                'publisher' => $m['publisher'] ?? '',
                'year'      => $m['year'] ?? '',
                'isbn'      => $isbn ?? '',
                'location'  => $m['location'] ?? '',
                'language'  => $m['language'] ?? 'de',
                'tags'      => $m['tags'] ?? '',
                'summary'   => $m['summary'] ?? '',
            ];

            $this->stand[$schluessel] = [
                'status'       => 'offen',
                'dublette'     => $dublette?->only(['id', 'title']),
                'cover'        => null,
                'beschreibung' => null,
                'meldung'      => match (true) {
                    ! empty($m['unsicher'])         => 'Schwer lesbar – bitte prüfen.',
                    $rohIsbn !== '' && $isbn === null => "ISBN „" . Str::limit($rohIsbn, 20) . "\" ist ungültig und wurde weggelassen.",
                    default                          => null,
                },
            ];
        }

        return $anzahl;
    }

    /** Schlägt das nächste offene Medium nach. Liefert false, wenn keines mehr offen ist. */
    public function ergaenzeNaechstes(): bool
    {
        $schluessel = array_key_first(array_filter($this->stand, fn ($s) => $s['status'] === 'offen'));

        if ($schluessel === null || ! isset($this->kandidaten[$schluessel])) {
            return false;
        }

        $import  = app(MediaImportService::class);
        $k       = $this->kandidaten[$schluessel];
        $treffer = $import->nachschlagen($k);

        if (! $treffer) {
            $this->stand[$schluessel]['status'] = 'nicht_gefunden';

            return $this->nochOffen();
        }

        // Eigene Angaben behalten Vorrang, nachgeschlagen werden nur Lücken.
        foreach (['title', 'author', 'publisher', 'year', 'isbn'] as $feld) {
            if (trim((string) ($k[$feld] ?? '')) === '' && ! empty($treffer[$feld])) {
                $this->kandidaten[$schluessel][$feld] = (string) $treffer[$feld];
            }
        }

        $this->stand[$schluessel]['status']       = 'gefunden';
        $this->stand[$schluessel]['cover']        = $treffer['cover_url'] ?? null;
        $this->stand[$schluessel]['beschreibung'] = $treffer['description'] ?? null;

        // Mit der ISBN kann sich herausstellen, dass das Medium schon da ist.
        if (! $this->stand[$schluessel]['dublette']
            && $dublette = $import->findeDublette($this->kandidaten[$schluessel])) {
            $this->stand[$schluessel]['dublette']     = $dublette->only(['id', 'title']);
            $this->kandidaten[$schluessel]['auswahl'] = false;
        }

        return $this->nochOffen();
    }

    private function nochOffen(): bool
    {
        return array_filter($this->stand, fn ($s) => $s['status'] === 'offen') !== [];
    }

    /** Legt das nächste ausgewählte Medium an. Liefert false, wenn keines mehr ausgewählt ist. */
    public function legeNaechstesAn(): bool
    {
        $schluessel = array_key_first(array_filter($this->kandidaten, fn ($k) => ! empty($k['auswahl'])));

        if ($schluessel === null || ! isset($this->stand[$schluessel])) {
            return false;
        }

        $k             = $this->kandidaten[$schluessel];
        $k['location'] = ($k['location'] ?? '') ?: $this->standort;

        // Abgewählt wird in jedem Fall, sonst dreht sich die Schleife im Kreis.
        $this->kandidaten[$schluessel]['auswahl'] = false;

        $pruefung = Validator::make($k, [
            'type'      => ['required', 'in:' . implode(',', array_column(MediaType::cases(), 'value'))],
            'title'     => ['required', 'string', 'max:255'],
            'author'    => ['nullable', 'string', 'max:255'],
            'publisher' => ['nullable', 'string', 'max:255'],
            'year'      => ['nullable', 'integer', 'min:1800', 'max:' . (date('Y') + 1)],
            'isbn'      => ['nullable', 'string', fn ($feld, $wert, $fehler) => Isbn::normalisieren($wert) ?? $fehler('Die ISBN ist ungültig.')],
            'language'  => ['nullable', 'string', 'max:5'],
            'location'  => ['nullable', 'string', 'max:100'],
            'tags'      => ['nullable', 'string', 'max:1000'],
            'summary'   => ['nullable', 'string', 'max:10000'],
        ], [
            'title.required' => 'Der Titel fehlt.',
            'title.max'      => 'Der Titel ist zu lang.',
            'year.*'         => 'Das Jahr ist ungültig.',
            'location.max'   => 'Der Standort ist zu lang.',
        ]);

        if ($pruefung->fails()) {
            $this->stand[$schluessel]['meldung'] = $pruefung->errors()->first();

            return $this->nochAusgewaehlt();
        }

        $import = app(MediaImportService::class);

        // Die ISBN ist im Bestand eindeutig. Seit dem Einlesen kann das Medium
        // dazugekommen sein – auch durch eine andere Zeile dieser Liste.
        $dublette = $import->findeDublette($k);

        if ($dublette && ($this->stand[$schluessel]['dublette']['id'] ?? null) !== $dublette->id
            || $dublette && ($k['isbn'] ?? '') !== '' && $dublette->isbn) {
            $this->stand[$schluessel]['dublette'] = $dublette->only(['id', 'title']);
            $this->stand[$schluessel]['meldung']  = 'Nicht angelegt, weil schon im Bestand.';

            return $this->nochAusgewaehlt();
        }

        try {
            $import->anlegen(
                $k,
                auth()->user(),
                $this->stand[$schluessel]['cover'],
                $this->stand[$schluessel]['beschreibung'],
                $this->mitKi,
            );
        } catch (Throwable $e) {
            report($e);
            $this->stand[$schluessel]['meldung'] = 'Konnte nicht angelegt werden.';

            return $this->nochAusgewaehlt();
        }

        unset($this->kandidaten[$schluessel], $this->stand[$schluessel]);
        $this->angelegt++;

        return $this->nochAusgewaehlt();
    }

    private function nochAusgewaehlt(): bool
    {
        return array_filter($this->kandidaten, fn ($k) => ! empty($k['auswahl'])) !== [];
    }

    public function entfernen(string $schluessel): void
    {
        unset($this->kandidaten[$schluessel], $this->stand[$schluessel]);
    }
}; ?>

<div class="space-y-5" x-data="bestandsaufnahme($wire)">

    <div class="flex items-center justify-between gap-3">
        <h1 class="text-xl font-semibold text-gray-900">Bestandsaufnahme</h1>
        <a href="{{ route('media.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700">Zur Mediathek</a>
    </div>

    <div class="grid gap-4 sm:grid-cols-2">
        {{-- ── Regalfoto ──────────────────────────────────────────────────── --}}
        <div class="bg-blue-50 border border-blue-100 rounded-2xl p-5 space-y-3">
            <h2 class="text-sm font-medium text-blue-800">Regal fotografieren</h2>
            @if($fotoVerfuegbar)
                <p class="text-xs text-blue-700">
                    Gerade von vorn, etwa ein Regalbrett je Foto. Bitte keine Personen
                    oder Unterlagen mit Namen im Bild – das Foto wird zur Erkennung an
                    Anthropic übertragen und danach hier gelöscht.
                </p>
                <label class="inline-flex items-center px-4 py-2.5 bg-blue-600 text-white text-sm font-medium rounded-xl hover:bg-blue-700 cursor-pointer"
                       :class="beschaeftigt && 'opacity-50 pointer-events-none'">
                    <span x-text="aufgabe === 'foto' ? 'Foto wird ausgewertet …' : 'Foto aufnehmen oder wählen'">Foto aufnehmen oder wählen</span>
                    <input type="file" accept="image/*" class="sr-only" :disabled="beschaeftigt" @change="fotoSenden($event)">
                </label>
                @error('foto') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            @else
                <p class="text-xs text-blue-700">
                    Nicht verfügbar: Dafür muss ein Anthropic-API-Schlüssel hinterlegt sein.
                    Der CSV-Import funktioniert auch ohne.
                </p>
            @endif
        </div>

        {{-- ── CSV ────────────────────────────────────────────────────────── --}}
        <form wire:submit="csvEinlesen" class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3">
            <h2 class="text-sm font-medium text-gray-700">CSV-Datei einlesen</h2>
            <p class="text-xs text-gray-500">
                Die erste Zeile enthält die Spaltennamen. Nötig ist <strong>Titel</strong> oder <strong>ISBN</strong>;
                erkannt werden außerdem Autor, Verlag, Jahr, Typ, Sprache, Standort, Schlagwörter und Beschreibung.
                Höchstens {{ \App\Services\MediaCsvParser::MAX_ZEILEN }} Medien je Datei.
            </p>
            <input type="file" wire:model="csv" accept=".csv,.txt" aria-label="CSV-Datei" class="block w-full text-sm text-gray-600">
            @error('csv') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <button type="submit" wire:loading.attr="disabled" :disabled="beschaeftigt"
                    class="px-4 py-2.5 bg-gray-800 text-white text-sm font-medium rounded-xl hover:bg-gray-900 disabled:opacity-50">
                Einlesen
            </button>
        </form>
    </div>

    <div aria-live="polite" class="space-y-2">
        <p x-show="fehler" x-text="fehler" x-cloak class="text-sm text-red-700 bg-red-50 border border-red-100 rounded-lg px-3 py-2"></p>
        @if($fehler)
            <p class="text-sm text-red-700 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{{ $fehler }}</p>
        @endif
        @if($hinweis)
            <p class="text-sm text-blue-800 bg-blue-50 border border-blue-100 rounded-lg px-3 py-2">{{ $hinweis }}</p>
        @endif
        @if($angelegt)
            <p class="text-sm text-green-800 bg-green-50 border border-green-100 rounded-lg px-3 py-2">
                {{ $angelegt }} {{ $angelegt === 1 ? 'Medium' : 'Medien' }} angelegt.
                <a href="{{ route('media.barcode.batch') }}" class="underline">Etiketten für den gesamten Bestand drucken</a>
            </p>
        @endif
    </div>

    @if($kandidaten)
        {{-- ── Aktionen ───────────────────────────────────────────────────── --}}
        <div class="bg-white rounded-2xl border border-gray-200 p-5 space-y-4">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1">
                    <label for="standort" class="block text-sm font-medium text-gray-700 mb-1">Standort für alle ohne eigene Angabe</label>
                    <select id="standort" wire:model="standort" class="w-full rounded-xl border-gray-300 text-sm py-2.5">
                        <option value="">– kein Standort –</option>
                        @foreach($standorte as $loc)
                            <option value="{{ $loc->name }}">{{ $loc->fullLabel() }}</option>
                        @endforeach
                    </select>
                </div>
                @if($offen)
                    <button type="button" @click="durchlaufen('nachschlagen', 'ergaenzeNaechstes')" :disabled="beschaeftigt"
                            class="px-4 py-2.5 border border-blue-200 text-blue-700 text-sm font-medium rounded-xl hover:bg-blue-50 disabled:opacity-50">
                        <span x-show="aufgabe !== 'nachschlagen'">Titeldaten nachschlagen ({{ $offen }})</span>
                        <span x-show="aufgabe === 'nachschlagen'" x-cloak>Schlägt nach … noch {{ $offen }}</span>
                    </button>
                @endif
                <button type="button" @click="durchlaufen('anlegen', 'legeNaechstesAn')" :disabled="beschaeftigt || {{ $ausgewaehlt ? 'false' : 'true' }}"
                        class="px-4 py-2.5 bg-blue-600 text-white text-sm font-medium rounded-xl hover:bg-blue-700 disabled:opacity-50">
                    <span x-show="aufgabe !== 'anlegen'">Ausgewählte anlegen ({{ $ausgewaehlt }})</span>
                    <span x-show="aufgabe === 'anlegen'" x-cloak>Legt an … noch {{ $ausgewaehlt }}</span>
                </button>
                <button type="button" x-show="aufgabe === 'nachschlagen' || aufgabe === 'anlegen'" x-cloak @click="abbrechen = true"
                        class="px-4 py-2.5 text-sm text-gray-600 hover:text-gray-900">Anhalten</button>
            </div>
            @if($fotoVerfuegbar)
                <label class="flex items-start gap-2 text-sm text-gray-700">
                    <input type="checkbox" wire:model="mitKi" class="mt-0.5 rounded border-gray-300 text-blue-600">
                    <span>Zusammenfassung, Zielgruppe und Schlagwörter von der KI ergänzen lassen
                        <span class="block text-xs text-gray-500">Dauert länger und verursacht je Medium Kosten beim KI-Anbieter.</span></span>
                </label>
            @endif
        </div>

        {{-- ── Vorschlagsliste ────────────────────────────────────────────── --}}
        <ul class="space-y-3">
            @foreach($kandidaten as $id => $k)
                @continue(! isset($stand[$id]))
                <li wire:key="{{ $id }}" class="bg-white rounded-2xl border border-gray-200 p-4 flex gap-3">
                    <input type="checkbox" wire:model.live="kandidaten.{{ $id }}.auswahl" :disabled="beschaeftigt"
                           aria-label="Anlegen: {{ $k['title'] ?? '' }}"
                           class="mt-3 rounded border-gray-300 text-blue-600">
                    <div class="flex-1 min-w-0 space-y-2">
                        <div class="grid gap-2 sm:grid-cols-7">
                            <input type="text" wire:model="kandidaten.{{ $id }}.title" placeholder="Titel" aria-label="Titel"
                                   class="sm:col-span-5 rounded-lg border-gray-300 text-sm font-medium">
                            <select wire:model="kandidaten.{{ $id }}.type" aria-label="Medientyp" class="sm:col-span-2 rounded-lg border-gray-300 text-sm">
                                @foreach($typen as $t)
                                    <option value="{{ $t->value }}">{{ $t->label() }}</option>
                                @endforeach
                            </select>
                            <input type="text" wire:model="kandidaten.{{ $id }}.author" placeholder="Autor/in" aria-label="Autor/in"
                                   class="sm:col-span-2 rounded-lg border-gray-300 text-sm">
                            <input type="text" wire:model="kandidaten.{{ $id }}.publisher" placeholder="Verlag" aria-label="Verlag"
                                   class="sm:col-span-2 rounded-lg border-gray-300 text-sm">
                            <input type="text" inputmode="numeric" wire:model="kandidaten.{{ $id }}.year" placeholder="Jahr" aria-label="Jahr"
                                   class="rounded-lg border-gray-300 text-sm">
                            <input type="text" wire:model="kandidaten.{{ $id }}.isbn" placeholder="ISBN" aria-label="ISBN"
                                   class="sm:col-span-2 rounded-lg border-gray-300 text-sm font-mono">
                        </div>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                            @if($stand[$id]['dublette'])
                                <a href="{{ route('media.show', $stand[$id]['dublette']['id']) }}" target="_blank"
                                   class="text-amber-700 underline">Schon im Bestand: {{ $stand[$id]['dublette']['title'] }}</a>
                            @endif
                            @if($stand[$id]['meldung'])
                                <span class="text-amber-700">{{ $stand[$id]['meldung'] }}</span>
                            @endif
                            @if($stand[$id]['status'] === 'gefunden')
                                <span class="text-green-700">Titeldaten ergänzt{{ $stand[$id]['cover'] ? ', mit Cover' : '' }} – Ausgabe bitte prüfen</span>
                            @elseif($stand[$id]['status'] === 'nicht_gefunden')
                                <span class="text-gray-500">Keine Titeldaten gefunden</span>
                            @endif
                            <button type="button" wire:click="entfernen('{{ $id }}')" :disabled="beschaeftigt"
                                    class="ml-auto text-gray-400 hover:text-red-600">Entfernen</button>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    <script>
        window.bestandsaufnahme = function ($wire) {
            return {
                aufgabe: null,
                abbrechen: false,
                fehler: null,

                get beschaeftigt() { return this.aufgabe !== null; },

                // Handyfotos sind oft größer als das Upload-Limit. Verkleinern im
                // Browser spart zudem Datenvolumen und macht aus HEIC ein JPEG.
                async verkleinern(datei) {
                    try {
                        const bild   = await createImageBitmap(datei, { imageOrientation: 'from-image' });
                        const faktor = Math.min({{ \App\Services\ShelfPhotoService::MAX_KANTE }} / Math.max(bild.width, bild.height), 1);
                        const flaeche = document.createElement('canvas');
                        flaeche.width  = Math.round(bild.width * faktor);
                        flaeche.height = Math.round(bild.height * faktor);
                        flaeche.getContext('2d').drawImage(bild, 0, 0, flaeche.width, flaeche.height);
                        const blob = await new Promise(fertig => flaeche.toBlob(fertig, 'image/jpeg', 0.88));
                        return blob ? new File([blob], 'regal.jpg', { type: 'image/jpeg' }) : datei;
                    } catch (_) {
                        return datei; // Der Server prüft das Original.
                    }
                },

                async fotoSenden(ereignis) {
                    const datei = ereignis.target.files[0];
                    ereignis.target.value = '';
                    if (! datei || this.beschaeftigt) return;

                    this.aufgabe = 'foto';
                    this.fehler  = null;
                    try {
                        const klein = await this.verkleinern(datei);
                        await new Promise((fertig, fehler) => $wire.upload('foto', klein, fertig, fehler));
                        await $wire.fotoAuswerten();
                    } catch (_) {
                        this.fehler = 'Das Foto konnte nicht übertragen werden. Bitte erneut versuchen.';
                    } finally {
                        this.aufgabe = null;
                    }
                },

                async durchlaufen(aufgabe, methode) {
                    if (this.beschaeftigt) return;

                    this.aufgabe   = aufgabe;
                    this.abbrechen = false;
                    this.fehler    = null;
                    try {
                        while (! this.abbrechen && await $wire[methode]()) { /* nächstes Medium */ }
                    } catch (_) {
                        this.fehler = 'Die Verbindung wurde unterbrochen. Bereits Angelegtes bleibt erhalten – bitte erneut starten.';
                    } finally {
                        this.aufgabe = null;
                    }
                },
            };
        };
    </script>
</div>
