<?php

declare(strict_types=1);

namespace Sammlungen\ViewModel;

use Sammlungen\Dto\SammlungDto;
use Sammlungen\Repository\SammlungenRepository;
use Sammlungen\Service\BereichSicht;
use Sammlungen\Service\CollectionService;
use Sammlungen\Service\ExifService;
use Sammlungen\Service\MedienPfad;
use Sammlungen\Service\Postkarten;
use Sammlungen\SammlungenModule;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Webtrees;

/**
 * Baut das Daten-Array fuer den sammlungen-View aus mehreren Quellen
 * (Repository, CollectionService, ExifService) zusammen.
 *
 * Trennt Daten-Aufbereitung vom Request-Handler.
 */
final class SammlungenViewModel
{
    private const SLUG_UNLINKED = '__unlinked__';

    /**
     * Obergrenze fuer die Anzahl Namen, die pro Bild ins data-info-JSON der
     * Galerie-Kachel wandern. Ein Wappen kann an mehrere hundert Personen
     * haengen; ungebremst blaeht das die Seite auf mehrere MB auf und laesst
     * die Lightbox-Kopfzeile das Bild aus dem Layout druecken (Issue #13).
     */
    public const MAX_PERSONEN_JE_BILD = 25;

    /** Was der Browser als Kachel zeigen kann; alles andere ist eine Datei in der Liste. */
    public const BILD_FORMATE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Im Dienst der App-Schnittstelle: dann merkt sich das ViewModel nichts
     * beim Nutzer. Die App bestimmt Seitengroesse und Darstellung selbst und
     * darf damit nicht die Wahl ueberschreiben, die derselbe Nutzer im
     * Browser getroffen hat.
     */
    private bool $stumm = false;

    public function __construct(
        private readonly SammlungenRepository $sammlungenRepository,
        private readonly CollectionService    $collectionService,
        private readonly ExifService          $exifService,
        private readonly SammlungenModule     $module,
    ) {}

    /**
     * Hauptmethode: liefert das komplette $data-Array fuer viewResponse().
     *
     * @param array<string,mixed> $queryParams
     * @return array<string,mixed>
     */
    public function aufbauen(?Tree $tree, array $queryParams): array
    {
        $kategorie = trim((string) ($queryParams['kategorie'] ?? ''));
        $typParam  = trim((string) ($queryParams['typ'] ?? ''));

        if ($tree === null) {
            return $this->leereDaten($kategorie);
        }

        // (a) Automatische Sammlungen aus media_file
        $mediaSammlungen = $this->sammlungenRepository->alleSammlungen($tree);

        // (b) Manuell verwaltete Sammlungen + Ordner-Statistiken
        $manuell = $this->manuelleAnreichern($tree, $this->collectionService->aktive($tree));

        // (c) Automatische filtern: keine Duplikate zu manuellen Slugs
        $manuelleSlugs = array_map(static fn (object $c) => $c->slug, $manuell);
        $automatisch   = array_values(array_filter(
            $mediaSammlungen,
            static fn (SammlungDto $s) => !in_array($s->typ, $manuelleSlugs, true)
        ));

        // (d) Nicht-eingebundene Medien (fuer Banner auf Uebersicht)
        $unverknuepftTypen = $this->sammlungenRepository->anzahlNachTypOhneVerknuepfung($tree);

        // (e) Freier Bestand vom Dateisystem her: alles im Archiv, was im
        // Stammbaum nirgends auftaucht. Die Abfrage unter (d) kennt nur
        // Medienobjekte - ein Archiv aus reinen Dateien meldete dort null,
        // obwohl tausende Dateien dalagen.
        $freieDateien = $this->collectionService->nichtEingebundeneDateien($tree);

        // Aktive Sammlung bestimmen
        $aktive = $this->aktiveBestimmen($tree, $kategorie, $typParam, $manuell, $automatisch, $unverknuepftTypen);

        // Galerie-Daten fuer manuelle Sammlung (kein Ordner) laden
        if ($aktive !== null && $aktive['typ'] === 'manuell') {
            $aktive = $this->manuelleGalerieAnreichern($tree, $aktive, $queryParams);
        }

        // Galerie-Daten fuer Ordner-basierte Sammlung laden
        if ($aktive !== null && $aktive['typ'] === 'ordner') {
            $aktive = $this->ordnerGalerieAnreichern($tree, $aktive, $queryParams);
        }

        // Manuelle Fotogalerien (kein Ordner, Ansicht=foto) fuer "+ Zu Sammlung"-Button
        $manuelleGalerien = array_values(array_filter(
            $this->collectionService->aktive($tree),
            static fn (object $s) => ($s->ordner === null || $s->ordner === '') && $s->ansicht === 'foto'
        ));

        return [
            'title'              => I18N::translate('Collections'),
            'tree'               => $tree,
            'kategorie'          => $kategorie,
            'sammlungen'         => [
                'manuell'     => $manuell,
                'automatisch' => $automatisch,
            ],
            'aktive'             => $aktive,
            'unverknuepft_typen' => $unverknuepftTypen,
            'freie_dateien'      => $freieDateien,
            'istAdmin'           => Auth::isAdmin(),
            'mediaDateiRoute'    => 'sammlungen.media-datei',
            'manuelleGalerien'   => $manuelleGalerien,
            'toggleRoute'        => route('sammlungen.sammlung-medium', ['tree' => $tree->name()]),
        ];
    }


    /**
     * Dieselbe Aufbereitung fuer die App-Schnittstelle: Sammlung, Seite und
     * Seitengroesse kommen aus dem Aufruf, und nichts davon wird beim Nutzer
     * gemerkt. Alles andere - Zugriffsregeln, EXIF, Personen, Blaettern -
     * bleibt die eine Fassung, die auch die Galerie zeigt.
     *
     * @return array<string,mixed>
     */
    public function fuerSchnittstelle(Tree $tree, string $kategorie, string $typ, int $seite, int $proSeite): array
    {
        $this->stumm = true;

        try {
            return $this->aufbauen($tree, [
                'kategorie' => $kategorie,
                'typ'       => $typ,
                'seite'     => (string) $seite,
                'pro_seite' => (string) $proSeite,
            ]);
        } finally {
            $this->stumm = false;
        }
    }

    /**
     * Eintraege je Seite - aus der Adresse, sonst aus der Merkung des Nutzers,
     * sonst die Einstellung des Moduls.
     *
     * Bisher galt eine modulweite Zahl fuer alle und fuer jedes Geraet gleich.
     * Auf einem grossen Schirm sind 50 Bilder wenig, auf dem Telefon sind
     * dieselben 50 mehrere Megabyte (Issue #23). Die Grenzen des Moduls gelten
     * weiter: wer 5000 in die Adresse schreibt, bekommt die Obergrenze.
     */
    private function proSeite(array $queryParams): int
    {
        $wunsch = $queryParams['pro_seite'] ?? null;

        if ($wunsch !== null) {
            $wert = SammlungenModule::normalisierePerPage($wunsch);
            $this->merken('pro-seite', (string) $wert);

            return $wert;
        }

        $gemerkt = $this->gemerkt('pro-seite');

        return $gemerkt === ''
            ? $this->module->perPage()
            : SammlungenModule::normalisierePerPage($gemerkt);
    }

    /**
     * Darstellung einer Bildersammlung: Raster oder grosse Einzelbilder.
     *
     * Nur fuer Sammlungen, in denen beides sinnvoll ist. Bei einer
     * Dokumentensammlung waere ein Foto-Raster ein Gitter aus PDF-Symbolen -
     * die Wahl des Verwalters bleibt dort stehen.
     */
    private function ansichtWaehlen(string $ansicht, array $queryParams): string
    {
        if (!in_array($ansicht, ['foto', 'raster'], true)) {
            return $ansicht;
        }

        $wunsch = $queryParams['darstellung'] ?? null;

        if (in_array($wunsch, ['foto', 'raster'], true)) {
            $this->merken('darstellung', $wunsch);

            return $wunsch;
        }

        $gemerkt = $this->gemerkt('darstellung');

        return in_array($gemerkt, ['foto', 'raster'], true) ? $gemerkt : $ansicht;
    }

    /** Merkt eine Wahl beim angemeldeten Nutzer; Gaeste merken nichts. */
    private function merken(string $name, string $wert): void
    {
        $nutzer = Auth::user();

        if (!$this->stumm && $nutzer->id() !== 0) {
            $nutzer->setPreference('sammlungen-' . $name, $wert);
        }
    }

    private function gemerkt(string $name): string
    {
        $nutzer = Auth::user();

        return $nutzer->id() === 0 ? '' : $nutzer->getPreference('sammlungen-' . $name, '');
    }

    /** @return array<string,mixed> */
    private function leereDaten(string $kategorie): array
    {
        return [
            'title'              => I18N::translate('Collections'),
            'tree'               => null,
            'kategorie'          => $kategorie,
            'sammlungen'         => [],
            'aktive'             => null,
            'unverknuepft_typen' => [],
            'freie_dateien'      => ['gesamt' => 0, 'jeOrdner' => [], 'dateien' => 0],
            'istAdmin'           => false,
            'mediaDateiRoute'    => 'sammlungen.media-datei',
            'manuelleGalerien'   => [],
            'toggleRoute'        => '',
        ];
    }

    /**
     * Ordner-Sammlungen: anzahl + vorschau aus dem Dateisystem ergaenzen.
     *
     * @param list<object> $manuell
     * @return list<object>
     */
    private function manuelleAnreichern(Tree $tree, array $manuell): array
    {
        return array_map(function (object $s) use ($tree): object {
            if ($s->ordner !== null && $s->ordner !== '') {
                $s->anzahl   = $this->collectionService->anzahlDateienImOrdner($tree, $s->ordner);
                $s->vorschau = $this->collectionService->vorschauInOrdner($tree, $s->ordner, 3);
            } else {
                $s->anzahl   = null;
                $s->vorschau = [];
            }
            return $s;
        }, $manuell);
    }

    /**
     * Entscheidet anhand von $kategorie/$typParam, welche Detailansicht aktiv ist.
     *
     * @param list<object>       $manuell
     * @param list<SammlungDto>  $automatisch
     * @param array<string,int>  $unverknuepftTypen
     * @return array<string,mixed>|null
     */
    private function aktiveBestimmen(
        Tree   $tree,
        string $kategorie,
        string $typParam,
        array  $manuell,
        array  $automatisch,
        array  $unverknuepftTypen
    ): ?array {
        if ($kategorie === self::SLUG_UNLINKED) {
            return $this->aktiveUnverknuepft($tree, $typParam, $unverknuepftTypen);
        }

        if ($kategorie === '') {
            return null;
        }

        // Erst in manuellen Sammlungen suchen
        foreach ($manuell as $m) {
            if ($m->slug === $kategorie) {
                $typStr = ($m->ordner !== null && $m->ordner !== '') ? 'ordner' : 'manuell';
                return ['typ' => $typStr, 'sammlung' => $m];
            }
        }

        // Dann in automatischen
        foreach ($automatisch as $a) {
            if ($a->slug() === $kategorie) {
                return ['typ' => 'automatisch', 'sammlung' => $a];
            }
        }

        return null;
    }

    /**
     * Spezialfall: nicht-eingebundene Medien (Sonder-Slug __unlinked__).
     *
     * @param array<string,int> $unverknuepftTypen
     * @return array<string,mixed>
     */
    private function aktiveUnverknuepft(Tree $tree, string $typParam, array $unverknuepftTypen): array
    {
        // '__ohne_typ__' ist der Sentinel fuer Medien ohne Typangabe (leerer String)
        $typFuerQuery = $typParam === '__ohne_typ__' ? '' : $typParam;

        if ($typParam !== '') {
            // Galerie-Ansicht eines bestimmten Medientyps
            return [
                'typ'      => 'unverknuepft_galerie',
                'typ_key'  => $typFuerQuery,
                'typ_name' => $typFuerQuery !== ''
                    ? SammlungDto::typBezeichnung($typFuerQuery)
                    : I18N::translate('Without type'),
                'anzahl'   => $unverknuepftTypen[$typFuerQuery] ?? 0,
                'medien'   => $this->sammlungenRepository->medienOhneVerknuepfung($tree, $typFuerQuery, 0, $this->module->perPage()),
                'vorschau' => $this->sammlungenRepository->queryVorschauOhneVerknuepfung($tree, $typFuerQuery, 3),
            ];
        }

        // Typ-Uebersicht
        return [
            'typ'      => 'unverknuepft',
            'typen'    => $unverknuepftTypen,
            'gesamt'   => array_sum($unverknuepftTypen),
            'vorschau' => $this->sammlungenRepository->queryVorschauOhneVerknuepfung($tree, '', 3),
        ];
    }

    /**
     * Laedt Bilder und uebrige Dateien einer manuellen Sammlung (pfad-basiert, ohne Ordner).
     *
     * @param array<string,mixed> $aktive
     * @param array<string,mixed> $queryParams
     * @return array<string,mixed>
     */
    private function manuelleGalerieAnreichern(Tree $tree, array $aktive, array $queryParams): array
    {
        $s        = $aktive['sammlung'];
        $perSeite = $this->proSeite($queryParams);
        $seite    = max(1, (int) ($queryParams['seite'] ?? 1));
        $gesamt   = $this->collectionService->anzahlPfadeSammlung($tree, $s->id);
        $pfade    = $this->collectionService->pfadeDerSammlung($tree, $s->id, 0, max(1, $gesamt));
        $teile    = self::manuelleAufteilen($pfade, (string) ($s->ansicht ?? 'foto'), $seite, $perSeite);

        $mediaBase = MedienPfad::wurzel($tree);

        $bilder = [];
        foreach ($teile['bilder'] as $eintrag) {
            $bilder[] = [
                ...$eintrag,
                'exif'          => $this->exifMitSicht($tree, $mediaBase . $eintrag['pfad']),
                'personen'        => [],
                'personen_gesamt' => 0,
                'wt'              => null,
                'in_sammlungen'   => [],
            ];
        }

        // In der Dokumentenliste stehen auch Scans. Ihre Bilddaten gehen an
        // die App wie bisher, deshalb bekommen sie hier ihr EXIF.
        $weitere = $teile['weitere'];
        if (($s->ansicht ?? 'foto') === 'dokument') {
            foreach ($weitere as &$datei) {
                if (in_array($datei['format'], self::BILD_FORMATE, true)) {
                    $datei['exif'] = $this->exifMitSicht($tree, $mediaBase . $datei['pfad']);
                }
            }
            unset($datei);
        }

        return [
            ...$aktive,
            'bilder'        => $bilder,
            'weitere'       => $weitere,
            'istBild'       => true,
            'istRaster'     => false,
            'istGemischt'   => false,
            'anzahl'        => $teile['anzahl'],
            'datei_anzahl'  => $gesamt,
            'seite'         => $teile['seite'],
            'seiten_gesamt' => $teile['seiten'],
            'per_seite'     => $perSeite,
        ];
    }

    /**
     * Teilt die Dateien einer manuellen Sammlung nach dem eingestellten
     * Anzeigetyp auf - wie es die Ordner-Sammlung tut.
     *
     * Bis 1.10.0 galt jede Datei als Bild. Eine .md oder .pdf wurde als <img>
     * ausgegeben, lud nicht und verschwand ohne Hinweis; gezaehlt wurde sie
     * trotzdem als "Foto" (Issue #26).
     *
     *  - dokument:  alles seitenweise als Liste, auch die Bilder - der
     *               Anzeigetyp heisst "Liste, auch fuer JPG-Scans". 1.10.1
     *               liess die Bilder hier weg; Sammlungen aus Scans waren
     *               damit leer (Issue #27).
     *  - gemischt:  alles seitenweise, Bilder im Raster, der Rest als Liste
     *  - sonst:     Bilder seitenweise, der Rest vollstaendig als Liste darunter
     *
     * @param list<array{pfad:string,m_id:?string}> $pfade
     * @return array{anzahl:int,seite:int,seiten:int,bilder:list<array<string,mixed>>,weitere:list<array<string,mixed>>}
     */
    public static function manuelleAufteilen(array $pfade, string $ansicht, int $seite, int $perSeite): array
    {
        $dateien = array_map(static fn (array $e): array => [
            'pfad'   => $e['pfad'],
            'datei'  => basename($e['pfad']),
            'format' => strtolower(pathinfo($e['pfad'], PATHINFO_EXTENSION)),
            'm_id'   => $e['m_id'],
            'titel'  => '',
        ], $pfade);

        $istBild = static fn (array $d): bool => in_array($d['format'], self::BILD_FORMATE, true);
        $bilder  = array_values(array_filter($dateien, $istBild));
        $andere  = array_values(array_filter($dateien, static fn (array $d): bool => !$istBild($d)));

        $anzeige = match ($ansicht) {
            'dokument', 'gemischt' => $dateien,
            default                => $bilder,
        };

        $perSeite = max(1, $perSeite);
        $seiten   = max(1, (int) ceil(count($anzeige) / $perSeite));
        $seite    = min(max(1, $seite), $seiten);
        $aufSeite = array_slice($anzeige, ($seite - 1) * $perSeite, $perSeite);

        return [
            'anzahl'  => count($anzeige),
            'seite'   => $seite,
            'seiten'  => $seiten,
            'bilder'  => $ansicht === 'dokument' ? [] : array_values(array_filter($aufSeite, $istBild)),
            'weitere' => match ($ansicht) {
                'dokument' => $aufSeite,
                'gemischt' => array_values(array_filter($aufSeite, static fn (array $d): bool => !$istBild($d))),
                default    => $andere,
            },
        ];
    }

    /**
     * Reicht die Bilder einer gemischten Dateiliste durch $anreichern und
     * setzt sie an ihre Stelle zurueck; alles andere bleibt, die Reihenfolge
     * auch.
     *
     * @param list<array<string,mixed>> $dateien
     * @param callable(list<array<string,mixed>>): list<array<string,mixed>> $anreichern
     * @return list<array<string,mixed>>
     */
    public static function bilderErsetzen(array $dateien, callable $anreichern): array
    {
        $dateien = array_values($dateien);
        $stellen = array_keys(array_filter(
            $dateien,
            static fn (array $d): bool => in_array($d['format'], self::BILD_FORMATE, true)
        ));

        if ($stellen === []) {
            return $dateien;
        }

        $bilder = array_values($anreichern(array_map(static fn (int $i): array => $dateien[$i], $stellen)));

        foreach ($stellen as $n => $i) {
            $dateien[$i] = $bilder[$n] ?? $dateien[$i];
        }

        return $dateien;
    }

    /**
     * Welche Dateien eines Ordners die Ansicht zeigt und zaehlt.
     *
     * Dokumentenliste und Gemischt zeigen alles. Seit 1.0.8 liess die
     * Dokumentenliste Bilder weg, obwohl der Anzeigetyp "Liste, auch fuer
     * JPG-Scans" heisst (Issue #27) - ein Ordner mit gescannten Urkunden
     * blieb leer. Foto und Raster zaehlen nur Bilder; Video, Audio und
     * Dokumente stehen dort als Liste darunter.
     *
     * @param list<array<string,mixed>> $alleDateien
     * @return list<array<string,mixed>>
     */
    public static function ordnerAnzeige(array $alleDateien, string $ansicht): array
    {
        if (in_array($ansicht, ['dokument', 'gemischt'], true)) {
            return array_values($alleDateien);
        }

        return array_values(array_filter(
            $alleDateien,
            static fn (array $d): bool => in_array($d['format'], self::BILD_FORMATE, true)
        ));
    }

    /**
     * Laedt Galerie/Liste einer ordner-basierten Sammlung inkl. EXIF + webtrees-Daten.
     *
     * @param array<string,mixed> $aktive
     * @param array<string,mixed> $queryParams
     * @return array<string,mixed>
     */
    private function ordnerGalerieAnreichern(Tree $tree, array $aktive, array $queryParams): array
    {
        $s            = $aktive['sammlung'];
        $ansicht      = $this->ansichtWaehlen($s->ansicht ?? 'foto', $queryParams);
        $istPostkarte = $ansicht === Postkarten::ANSICHT;
        $istBild      = in_array($ansicht, ['foto', 'raster', 'gemischt', Postkarten::ANSICHT], true);
        $istRaster    = $ansicht === 'raster';
        $istGemischt  = $ansicht === 'gemischt';
        $perSeite     = $this->proSeite($queryParams);
        $seite        = max(1, (int) ($queryParams['seite'] ?? 1));

        $bildFormate = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        // Dateisystem-Scan fuer ALLE Dateien (schnell, kein Imagick)
        $alleDateien   = $this->collectionService->alleDateienInOrdner($tree, $s->ordner);
        $gesamtDateien = count($alleDateien);

        $aktive['istPostkarte'] = $istPostkarte;

        if ($istPostkarte) {
            return $this->postkartenAnreichern($tree, $aktive, $alleDateien, $perSeite, $seite);
        }

        // Nur die in dieser Ansicht tatsaechlich darstellbaren Dateien zaehlen/paginieren,
        // damit der Zaehler ehrlich ist (sonst werden z. B. Video/Audio als "Fotos" mitgezaehlt).
        $anzeige = self::ordnerAnzeige($alleDateien, $ansicht);

        $gesamtAnzahl = count($anzeige);
        $seitenGesamt = max(1, (int) ceil($gesamtAnzahl / $perSeite));
        $seite        = min($seite, $seitenGesamt);
        $seiteDateien = array_slice($anzeige, ($seite - 1) * $perSeite, $perSeite);

        $aktive['anzahl']        = $gesamtAnzahl;      // in dieser Ansicht angezeigte Objekte
        $aktive['datei_anzahl']  = $gesamtDateien;     // alle Dateien im Ordner (inkl. Video/Audio/...)
        $aktive['istBild']       = $istBild;
        $aktive['istRaster']     = $istRaster;
        $aktive['istGemischt']   = $istGemischt;
        $aktive['seite']         = $seite;
        $aktive['seiten_gesamt'] = $seitenGesamt;
        $aktive['per_seite']     = $perSeite;

        if (!$istBild) {
            // Die Scans der Seite bekommen EXIF und webtrees-Daten wie in jeder
            // Bildansicht. Die Liste im Browser braucht sie nicht, die App
            // schon: ihr Bearbeiten-Dialog fuellt Datum und Beschreibung daraus
            // vor - leer waere eine Einladung, Vorhandenes zu ueberschreiben.
            $aktive['alle'] = self::bilderErsetzen(
                $seiteDateien,
                fn (array $bilder): array => $this->bilderAnreichern($tree, $bilder)
            );

            return $aktive;
        }

        // Bilder dieser Seite filtern und mit EXIF + webtrees-Daten anreichern
        $bilder = array_values(array_filter(
            $seiteDateien,
            static fn ($d) => in_array($d['format'], ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
        ));

        $aktive['bilder'] = $this->bilderAnreichern($tree, $bilder);

        // Gemischt: zusaetzlich Nicht-Bilder als Dokumentenliste
        if ($istGemischt) {
            $aktive['dokumente'] = array_values(array_filter(
                $seiteDateien,
                static fn ($d) => !in_array($d['format'], ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
            ));
        } else {
            // Foto/Raster: Nicht-Bilder (Video/Audio/Dokumente) als abspielbare Liste
            // unter der Galerie zeigen, statt sie nur zu zaehlen.
            $aktive['weitere'] = array_values(array_filter(
                $alleDateien,
                static fn ($d) => !in_array($d['format'], $bildFormate, true)
            ));
        }

        return $aktive;
    }

    /**
     * EXIF, webtrees-Daten und Sammlungszugehoerigkeit fuer die Bilder einer
     * Seite - in drei Abfragen fuer alle, nicht drei je Bild.
     *
     * @param list<array<string,mixed>> $bilder
     * @return list<array<string,mixed>>
     */
    private function bilderAnreichern(Tree $tree, array $bilder): array
    {
        $mediaBase = MedienPfad::wurzel($tree);
        foreach ($bilder as &$bild) {
            $bild['exif'] = $this->exifMitSicht($tree, $mediaBase . $bild['pfad']);
        }
        unset($bild);

        // Batch-Query fuer webtrees-Daten
        $mIds    = array_values(array_filter(array_column($bilder, 'm_id')));
        $wtDaten = $this->collectionService->webtreesDatenFuerMediaIds($tree, $mIds);

        // Sammlungszugehoerigkeit fuer die ganze Seite in einer Abfrage statt
        // einer je Bild.
        $sammlungenJePfad = $this->collectionService->sammlungenFuerPfade(
            $tree,
            array_column($bilder, 'pfad')
        );

        foreach ($bilder as &$bild) {
            $wt = $bild['m_id'] !== null ? ($wtDaten[$bild['m_id']] ?? null) : null;

            // Ein Wappen kann an hunderten Personen haengen. Nur die ersten
            // MAX_PERSONEN_JE_BILD ins Markup geben und die Gesamtzahl separat
            // mitfuehren – die Views zeigen "… und N weitere" mit Verweis auf
            // die webtrees-Medienseite, wo ohnehin alle Verknuepfungen stehen.
            $gesamtPersonen = $wt !== null ? count($wt['personen']) : 0;
            if ($wt !== null && $gesamtPersonen > self::MAX_PERSONEN_JE_BILD) {
                $wt['personen'] = array_slice($wt['personen'], 0, self::MAX_PERSONEN_JE_BILD);
            }

            $bild['personen']        = $wt !== null ? array_column($wt['personen'], 'name') : [];
            $bild['personen_gesamt'] = $gesamtPersonen;
            $bild['wt']              = $wt;
            $bild['in_sammlungen']   = $sammlungenJePfad[$bild['pfad']] ?? [];
        }
        unset($bild);

        return $bilder;
    }

    /**
     * EXIF/XMP einer Datei fuer die Galerie. Die Gesichter darin sind schon
     * nach den Regeln von webtrees gefiltert und tragen die Adresse der
     * Personenseite - die Lightbox zeigt sie beim Darueberfahren.
     *
     * @return array<string,mixed>
     */
    private function exifMitSicht(Tree $tree, string $voll): array
    {
        $exif = $this->exifService->leseMeta($voll);
        $exif['bereiche'] = BereichSicht::fuer($tree, $exif['bereiche'], true);

        return $exif;
    }

    /**
     * Postkarten: die Dateien des Ordners zu Karten gekoppelt, seitenweise
     * ueber Karten (nicht Dateien), beide Seiten angereichert.
     *
     * Jede Karte traegt zusaetzlich die Abschnitte ihrer Beschreibung (Motiv,
     * Transkription, Notiz) - die Ansicht soll nicht selbst parsen muessen.
     * Massgeblich ist die Vorderseite; steht dort nichts, die Rueckseite.
     *
     * @param array<string,mixed>       $aktive
     * @param list<array<string,mixed>> $alleDateien
     * @return array<string,mixed>
     */
    private function postkartenAnreichern(Tree $tree, array $aktive, array $alleDateien, int $perSeite, int $seite): array
    {
        $bildFormate = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        $karten       = Postkarten::gruppieren($alleDateien);
        $gesamtAnzahl = count($karten);
        $seitenGesamt = max(1, (int) ceil($gesamtAnzahl / $perSeite));
        $seite        = min($seite, $seitenGesamt);
        $seiteKarten  = array_slice($karten, ($seite - 1) * $perSeite, $perSeite);

        // Beide Seiten in einem Rutsch anreichern, dann zurueck in die Karten.
        $flach = [];
        foreach ($seiteKarten as $karte) {
            $flach[] = $karte['vorderseite'];
            if ($karte['rueckseite'] !== null) {
                $flach[] = $karte['rueckseite'];
            }
        }

        $jePfad = [];
        foreach ($this->bilderAnreichern($tree, $flach) as $bild) {
            // Das Datum einer Karte ist der Poststempel, und den traegt nur
            // jemand von Hand ein (XMP). Ein Datum aus dem klassischen EXIF
            // ist bei Scans der Speichertag - stuende es hier, landete es
            // beim naechsten Speichern als Poststempel in beiden Dateien.
            if ($bild['exif']['datum_aus_exif'] ?? false) {
                $bild['exif']['datum']     = '';
                $bild['exif']['datum_iso'] = '';
            }
            $jePfad[$bild['pfad']] = $bild;
        }

        foreach ($seiteKarten as &$karte) {
            $karte['vorderseite'] = $jePfad[$karte['vorderseite']['pfad']];
            if ($karte['rueckseite'] !== null) {
                $karte['rueckseite'] = $jePfad[$karte['rueckseite']['pfad']];
            }

            $beschreibung = $karte['vorderseite']['exif']['beschreibung'];
            if ($beschreibung === '' && $karte['rueckseite'] !== null) {
                $beschreibung = $karte['rueckseite']['exif']['beschreibung'];
            }
            $karte['abschnitte'] = Postkarten::abschnitte($beschreibung);
        }
        unset($karte);

        $aktive['anzahl']        = $gesamtAnzahl;
        $aktive['datei_anzahl']  = count($alleDateien);
        $aktive['istBild']       = true;
        $aktive['istRaster']     = false;
        $aktive['istGemischt']   = false;
        $aktive['istPostkarte']  = true;
        $aktive['seite']         = $seite;
        $aktive['seiten_gesamt'] = $seitenGesamt;
        $aktive['per_seite']     = $perSeite;
        $aktive['karten']        = $seiteKarten;
        // Vorderseiten als 'bilder': was die Lightbox durchblaettert und die App als Eintraege bekommt.
        $aktive['bilder']        = array_map(static fn (array $k): array => $k['vorderseite'], $seiteKarten);
        $aktive['weitere']       = array_values(array_filter(
            $alleDateien,
            static fn ($d) => !in_array($d['format'], $bildFormate, true)
        ));

        return $aktive;
    }
}
