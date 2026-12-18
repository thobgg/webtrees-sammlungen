<?php
/**
 * Rendert alle Ansichten des Moduls ohne Datenbank – mit ECHTER
 * Uebersetzungslogik: die .mo wird gelesen und jeder Text durch sprintf()
 * geschickt, genau wie webtrees es tut (app/I18N.php:341-345).
 *
 * Laeuft als eigener Prozess, weil die I18N-Attrappe sonst mit der echten
 * Klasse aus dem webtrees-Autoloader kollidiert. AnsichtenRenderTest ruft ihn.
 *
 * Warum es das gibt: v1.2.6 stuerzte auf jeder Galerie ab, weil ein
 * uebersetzter Text einen Platzhalter ohne Argument hatte. Weder die
 * Unit-Tests noch die statische Analyse haben das bemerkt – sie pruefen
 * Struktur, nicht Laufzeit.
 *
 * Aufruf: php tests/ansichten-rendern.php <modulverzeichnis> <sprache>
 */

namespace Fisharebest\Webtrees {
    class I18N
    {
        public static array $texte = [];

        private static function uebersetze(string $s): string
        {
            return self::$texte[$s] ?? $s;
        }

        /** Wie webtrees: immer durch sprintf – auch ohne Argumente. */
        public static function translate(string $message, ...$args): string
        {
            return sprintf(self::uebersetze($message), ...$args);
        }

        public static function plural(string $e, string $m, int $n, ...$args): string
        {
            return sprintf(self::uebersetze($n === 1 ? $e : $m), ...$args);
        }

        public static function number(int|float $n): string
        {
            return (string) $n;
        }
    }
}

namespace Sammlungen {
    /** Attrappe: die Ansicht greift fuer den Rueckfallwert auf die Konstante zu. */
    class SammlungenModule
    {
        public const DEFAULT_PER_PAGE = 50;
    }
}

namespace Sammlungen\Dto {
    /**
     * Attrappe: die echte Klasse holt die Bezeichnungen aus webtrees
     * (SourceMediaType), das hier laeuft ohne webtrees. Die Methodennamen
     * muessen aber stimmen - sonst rendert der Test etwas, das es so nicht
     * gibt, und meldet gruen, waehrend die Seite live abstuerzt.
     */
    class Symbole
    {
        /** Attrappe: die echte Klasse bildet auf das ab, was webtrees zeichnet. */
        public static function fa(string $wunsch): string
        {
            $n = strtolower(trim($wunsch));
            return str_starts_with($n, 'fa-') ? $n : 'fa-' . $n;
        }
    }

    class SammlungDto
    {
        public const ICONS = ['photo' => 'fa-image'];

        /** @return array<string,string> */
        public static function typBezeichnungen(): array
        {
            return ['photo' => 'Fotos', 'painting' => 'Gemaelde', '' => 'Ohne Typ'];
        }

        public static function typBezeichnung(string $typ): string
        {
            return self::typBezeichnungen()[strtolower($typ)] ?? ucfirst($typ);
        }
    }
}

namespace Fisharebest\Webtrees\Http\RequestHandlers {
    class MediaPage {}
    class MediaFileThumbnail {}
    class IndividualPage {}
}

namespace {
    use Fisharebest\Webtrees\I18N;

    $modul   = rtrim($argv[1] ?? '', '/');
    $sprache = $argv[2] ?? 'de';

    /** Minimaler .mo-Leser – kein Autoloader, damit nichts mit webtrees kollidiert. */
    function mo_lesen(string $pfad): array {
        $roh = (string) file_get_contents($pfad);
        $magie = unpack('V', substr($roh, 0, 4))[1];
        $F = $magie === 0x950412de ? 'V' : 'N';
        $anzahl = unpack($F, substr($roh, 8, 4))[1];
        $oOff   = unpack($F, substr($roh, 12, 4))[1];
        $tOff   = unpack($F, substr($roh, 16, 4))[1];
        $texte = [];
        for ($i = 0; $i < $anzahl; $i++) {
            $o = unpack($F . 'len/' . $F . 'off', substr($roh, $oOff + $i * 8, 8));
            $t = unpack($F . 'len/' . $F . 'off', substr($roh, $tOff + $i * 8, 8));
            $quelle = substr($roh, $o['off'], $o['len']);
            $ziel   = substr($roh, $t['off'], $t['len']);
            if ($quelle === '') { continue; }
            $qTeile = explode("\0", $quelle);
            $zTeile = explode("\0", $ziel);
            $texte[$qTeile[0]] = $zTeile[0];
            if (isset($qTeile[1])) { $texte[$qTeile[1]] = $zTeile[1] ?? $zTeile[0]; }
        }
        return $texte;
    }

    $mo = $modul . '/resources/lang/' . $sprache . '.mo';
    if (is_file($mo)) {
        I18N::$texte = mo_lesen($mo);
    }
    echo "Sprache {$sprache}: " . count(I18N::$texte) . " Texte geladen\n";

    function route(string $n, array $p = []): string { return '/r/' . $n . '?' . http_build_query($p); }
    function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function csrf_token(): string { return 'tok'; }
    function nl2br_(string $s): string { return nl2br($s); }

    $tree = new class { public function name(): string { return 't1'; } public function id(): int { return 1; } };
    $treeName = 't1';
    $istAdmin = true;
    $toggleRoute = '/toggle';

    $sammlung = new class {
        public $farbe = '#abc'; public $icon = 'folder'; public $name = 'Test';
        public $beschreibung = 'Text'; public $ordner = 'Fotos'; public $slug = 'test';
        public $ansicht = 'raster'; public $id = 1; public $anzahl = 24;
        public $vorschauXrefs = []; public $reihenfolge = 0; public $aktiv = true;
        public $vorschau = ['M1', 'M2']; public $typ = 'photo';
        public function icon(): string { return 'fa-folder'; }
        public function slug(): string { return 'test'; }
    };
    $manuelleGalerien = [$sammlung];

    $bild = [
        'pfad' => 'a/b.jpg', 'datei' => 'b.jpg', 'format' => 'jpg', 'm_id' => 'M1', 'titel' => 'T',
        'exif' => ['beschreibung' => 'B', 'datum' => '1923', 'datum_iso' => '1923',
                   'personen' => ['X'], 'keywords' => ['K'],
                   'breite' => 10, 'hoehe' => 10, 'groesse_kb' => 1],
        'personen' => ['P'], 'personen_gesamt' => 300,
        'wt' => ['titel' => 'WT', 'notiz' => 'N', 'personen' => [['name' => 'P', 'xref' => 'I1']]],
        'in_sammlungen' => [1],
    ];
    $dok = ['pfad' => 'a/c.pdf', 'datei' => 'c.pdf', 'format' => 'pdf', 'm_id' => null, 'titel' => ''];

    // Postkarte: Vorderseite mit Rueckseite, dazu eine Einzelkarte - beide
    // Zweige der Kachel (mit und ohne Wende-Zeichen) sollen rendern.
    $bildUnsicher = $bild;
    $bildUnsicher['exif']['datum_unsicher'] = true;
    $karten = [
        ['schluessel' => 'PK_0001', 'vorderseite' => $bildUnsicher, 'rueckseite' => $bild,
         'abschnitte' => ['motiv' => 'Marktplatz', 'transkription' => "Liebe Mutter,\nwir sind da.", 'notiz' => 'Stempel unleserlich']],
        ['schluessel' => 'PK_0002', 'vorderseite' => $bild, 'rueckseite' => null,
         'abschnitte' => ['motiv' => '', 'transkription' => '', 'notiz' => '']],
    ];

    $ansichten = [
        'ordner/raster'   => ['istRaster' => true,  'istGemischt' => false, 'istBild' => true],
        'ordner/gemischt' => ['istRaster' => false, 'istGemischt' => true,  'istBild' => true],
        'ordner/foto'     => ['istRaster' => false, 'istGemischt' => false, 'istBild' => true],
        'ordner/dokument' => ['istRaster' => false, 'istGemischt' => false, 'istBild' => false],
        'ordner/postkarte' => ['istRaster' => false, 'istGemischt' => false, 'istBild' => true, 'istPostkarte' => true],
    ];

    $fehler = 0;

    foreach ($ansichten as $name => $flags) {
        foreach ([1, 3] as $seiten) {
            $aktive = array_merge([
                'typ' => 'ordner', 'sammlung' => $sammlung, 'anzahl' => 24, 'datei_anzahl' => 24,
                'seite' => 1, 'seiten_gesamt' => $seiten, 'per_seite' => 10,
                'bilder' => [$bild], 'weitere' => [$dok], 'dokumente' => [$dok], 'alle' => [$dok, ['pfad' => 'a/scan.jpg', 'datei' => 'scan.jpg', 'format' => 'jpg', 'm_id' => null, 'titel' => '']],
                'karten' => $karten,
            ], $flags);

            ob_start();
            try {
                include $modul . '/resources/views/partials/_detail-ordner.phtml';
                $html = ob_get_clean();
                printf("  %-18s %d Seite(n): ok (%d Zeichen)\n", $name, $seiten, strlen($html));
            } catch (\Throwable $ex) {
                ob_end_clean();
                printf("  %-18s %d Seite(n): FEHLER %s – %s @ %s:%d\n", $name, $seiten,
                    get_class($ex), $ex->getMessage(), basename($ex->getFile()), $ex->getLine());
                $fehler++;
            }
        }
    }

    // Manuelle Galerie
    // Mit und ohne Bilder: eine Dokumentenliste ohne Medienordner hat gar
    // keine Kachel, und genau die blieb bis 1.10.0 leer (Issue #26).
    foreach ([[1, [$bild]], [3, [$bild]], [1, []]] as [$seiten, $manuelleBilder]) {
        $aktive = ['typ' => 'manuell', 'sammlung' => $sammlung, 'anzahl' => 5,
                   'seite' => 1, 'seiten_gesamt' => $seiten, 'bilder' => $manuelleBilder,
                   'weitere' => [$dok, ['pfad' => 'a/scan.jpg', 'datei' => 'scan.jpg', 'format' => 'jpg', 'm_id' => null, 'titel' => '']]];
        ob_start();
        try {
            include $modul . '/resources/views/partials/_detail-manuell.phtml';
            $html = ob_get_clean();
            printf("  %-18s %d Seite(n): ok (%d Zeichen)\n", 'manuell', $seiten, strlen($html));
        } catch (\Throwable $ex) {
            ob_end_clean();
            printf("  %-18s %d Seite(n): FEHLER %s – %s @ %s:%d\n", 'manuell', $seiten,
                get_class($ex), $ex->getMessage(), basename($ex->getFile()), $ex->getLine());
            $fehler++;
        }
    }

    // --- Uebersicht + automatische Sammlung + unverknuepfte Galerie ---------
    // Diese drei blieben zunaechst aussen vor. Genau dort steckten die
    // fehlerhaften Platzhalter einer beigesteuerten Uebersetzung (sk, 08/2026):
    // "% ..." statt "%s ..." laesst sprintf() werfen und reisst die Seite mit.
    $auto = new class {
        public $name = 'Fotos'; public $anzahl = 42; public $typ = 'photo';
        public $vorschauXrefs = ['M1', 'M2']; public $vorschau = ['M1', 'M2'];
        public function icon(): string { return 'fa-image'; }
        public function slug(): string { return 'fotos'; }
    };
    $manuell            = [$sammlung];
    $automatisch        = [$auto];
    $unverknuepftGesamt = 7;
    $unverknuepftUrl    = fn (string $typ = ''): string => '/frei/' . $typ;
    $sammlungUrl        = fn (string $slug): string => '/s/' . $slug;
    $unverknuepft_typen = ['photo' => 5, '' => 2];
    $freie_dateien      = ['gesamt' => 1234, 'jeOrdner' => ['Familienfotos' => 900, 'Grabsteine' => 334], 'dateien' => 1826];

    $weitere = [
        'uebersicht' => ['partials/_uebersicht.phtml', []],
        'automatisch' => ['partials/_detail-manuell.phtml',
            ['typ' => 'automatisch', 'sammlung' => $auto, 'anzahl' => 42]],
        'unverknuepft' => ['partials/_unverknuepft-galerie.phtml',
            ['typ' => 'unverknuepft_galerie', 'typ_key' => 'photo', 'typ_name' => 'Fotos',
             'anzahl' => 42, 'medien' => ['M1'], 'vorschau' => ['M1']]],
    ];

    foreach ($weitere as $name => [$datei, $zusatzDaten]) {
        $aktive = $zusatzDaten;
        ob_start();
        try {
            include $modul . '/resources/views/' . $datei;
            $html = ob_get_clean();
            printf("  %-18s %s: ok (%d Zeichen)\n", $name, '-', strlen($html));
        } catch (\Throwable $ex) {
            ob_end_clean();
            printf("  %-18s %s: FEHLER %s – %s @ %s:%d\n", $name, '-',
                get_class($ex), $ex->getMessage(), basename($ex->getFile()), $ex->getLine());
            $fehler++;
        }
    }

    // Freier Bestand leer: der Abschnitt steht auch dann, mit einem Satz statt
    // Kacheln. Beide Zweige gehoeren gerendert - der leere ist bei den meisten
    // Installationen der haeufigere.
    $unverknuepftGesamt = 0;
    $unverknuepft_typen = [];
    $freie_dateien      = ['gesamt' => 0, 'jeOrdner' => [], 'dateien' => 0];
    $aktive             = [];
    ob_start();
    try {
        include $modul . '/resources/views/partials/_uebersicht.phtml';
        $html = ob_get_clean();
        printf("  %-18s %s: ok (%d Zeichen)\n", 'uebersicht_leer', '-', strlen($html));
    } catch (\Throwable $ex) {
        ob_end_clean();
        printf("  %-18s %s: FEHLER %s – %s @ %s:%d\n", 'uebersicht_leer', '-',
            get_class($ex), $ex->getMessage(), basename($ex->getFile()), $ex->getLine());
        $fehler++;
    }

    exit($fehler > 0 ? 1 : 0);
}
