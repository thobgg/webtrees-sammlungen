<?php

declare(strict_types=1);

namespace Sammlungen\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sammlungen\ViewModel\SammlungenViewModel;

/**
 * Regression zu Issue #26. Eine manuelle Sammlung (ohne Medienordner) hielt
 * jede Datei fuer ein Bild: .md und .pdf wurden als <img> ausgegeben, luden
 * nicht und verschwanden; uebrig blieb "12 Fotos" unter einer leeren Seite.
 * Der eingestellte Anzeigetyp wurde nicht beachtet.
 */
final class ManuelleAufteilungTest extends TestCase
{
    /** @return list<array{pfad:string,m_id:?string}> */
    private static function pfade(): array
    {
        return [
            ['pfad' => 'a/bild1.jpg',  'm_id' => 'M1'],
            ['pfad' => 'a/bild2.PNG',  'm_id' => null],
            ['pfad' => 'a/notiz.md',   'm_id' => null],
            ['pfad' => 'a/urkunde.pdf', 'm_id' => 'M2'],
            ['pfad' => 'a/zettel.txt', 'm_id' => null],
        ];
    }

    /** @param list<array<string,mixed>> $dateien */
    private static function namen(array $dateien): array
    {
        return array_column($dateien, 'datei');
    }

    /**
     * Issue #27: Der Anzeigetyp heisst "Liste, auch fuer JPG-Scans". 1.10.1
     * liess die Bilder weg - Sammlungen aus Scans waren leer.
     */
    public function testDokumentenlisteZeigtAllesAlsListeAuchBilder(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'dokument', 1, 50);

        self::assertSame([], $t['bilder']);
        self::assertSame(
            ['bild1.jpg', 'bild2.PNG', 'notiz.md', 'urkunde.pdf', 'zettel.txt'],
            self::namen($t['weitere'])
        );
        self::assertSame(5, $t['anzahl']);
    }

    public function testDokumentenlisteNurAusScansIstNichtLeer(): void
    {
        $scans = [['pfad' => 'kb/taufe.jpg', 'm_id' => null], ['pfad' => 'kb/heirat.jpeg', 'm_id' => 'M7']];
        $t     = SammlungenViewModel::manuelleAufteilen($scans, 'dokument', 1, 50);

        self::assertSame(2, $t['anzahl']);
        self::assertSame(['taufe.jpg', 'heirat.jpeg'], self::namen($t['weitere']));
    }

    /**
     * Keine Ansicht darf eine Datei verschlucken: was aufgenommen ist, steht
     * ueber alle Seiten gesehen genau einmal in Bildern oder Liste.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ansichten')]
    public function testKeineAnsichtVerliertEineDatei(string $ansicht): void
    {
        $gesehen = [];
        $seite   = 1;

        do {
            $t       = SammlungenViewModel::manuelleAufteilen(self::pfade(), $ansicht, $seite, 2);
            $gesehen = [...$gesehen, ...self::namen($t['bilder']), ...self::namen($t['weitere'])];
        } while (++$seite <= $t['seiten']);

        $gesehen = array_values(array_unique($gesehen));
        sort($gesehen);
        $alle = array_map('basename', array_column(self::pfade(), 'pfad'));
        sort($alle);

        self::assertSame($alle, $gesehen);
    }

    /** @return list<array{string}> */
    public static function ansichten(): array
    {
        return [['foto'], ['raster'], ['gemischt'], ['dokument'], ['postkarte'], ['unbekannt']];
    }

    public function testFotoSammlungVerliertIhreDokumenteNicht(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'foto', 1, 50);

        self::assertSame(['bild1.jpg', 'bild2.PNG'], self::namen($t['bilder']));
        self::assertSame(['notiz.md', 'urkunde.pdf', 'zettel.txt'], self::namen($t['weitere']));
        self::assertSame(2, $t['anzahl'], 'Als Fotos zaehlen nur Bilder.');
    }

    public function testDokumenteEinerFotoSammlungStehenAufJederSeite(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'foto', 2, 1);

        self::assertSame(2, $t['seiten']);
        self::assertSame(['bild2.PNG'], self::namen($t['bilder']));
        self::assertCount(3, $t['weitere']);
    }

    public function testGemischtBlaettertBilderUndDokumenteGemeinsam(): void
    {
        $eins = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'gemischt', 1, 3);
        $zwei = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'gemischt', 2, 3);

        self::assertSame(5, $eins['anzahl']);
        self::assertSame(2, $eins['seiten']);
        self::assertSame(['bild1.jpg', 'bild2.PNG'], self::namen($eins['bilder']));
        self::assertSame(['notiz.md'], self::namen($eins['weitere']));
        self::assertSame([], $zwei['bilder']);
        self::assertSame(['urkunde.pdf', 'zettel.txt'], self::namen($zwei['weitere']));
    }

    public function testSeiteJenseitsDesEndesLandetAufDerLetzten(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'dokument', 9, 2);

        self::assertSame(3, $t['seite']);
        self::assertSame(['zettel.txt'], self::namen($t['weitere']));
    }

    public function testEintraegeTragenWasDieListeBraucht(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'dokument', 1, 50);

        self::assertSame(
            ['pfad' => 'a/urkunde.pdf', 'datei' => 'urkunde.pdf', 'format' => 'pdf', 'm_id' => 'M2', 'titel' => ''],
            $t['weitere'][3]
        );
    }

    /**
     * Dieselbe Zusage gilt fuer Ordner-Sammlungen: die Dokumentenliste ist
     * eine Liste aller Dateien, auch der Scans (Issue #27, Nebenbemerkung).
     */
    public function testOrdnerDokumentenlisteZeigtAuchBilder(): void
    {
        $dateien = [
            ['pfad' => 'kb/taufe.jpg', 'format' => 'jpg'],
            ['pfad' => 'kb/urkunde.pdf', 'format' => 'pdf'],
            ['pfad' => 'kb/film.mp4', 'format' => 'mp4'],
        ];

        self::assertCount(3, SammlungenViewModel::ordnerAnzeige($dateien, 'dokument'));
        self::assertCount(3, SammlungenViewModel::ordnerAnzeige($dateien, 'gemischt'));
        self::assertSame(['kb/taufe.jpg'], array_column(SammlungenViewModel::ordnerAnzeige($dateien, 'foto'), 'pfad'));
        self::assertSame(['kb/taufe.jpg'], array_column(SammlungenViewModel::ordnerAnzeige($dateien, 'raster'), 'pfad'));
    }

    /**
     * Die Scans einer Dokumentenliste bekommen ihre Bilddaten, ohne dass die
     * Liste umsortiert wird oder ein Dokument angefasst wird.
     */
    public function testBilderEinerListeWerdenAnOrtUndStelleAngereichert(): void
    {
        $dateien = [
            ['pfad' => 'a.pdf', 'format' => 'pdf'],
            ['pfad' => 'b.jpg', 'format' => 'jpg'],
            ['pfad' => 'c.mp4', 'format' => 'mp4'],
            ['pfad' => 'd.png', 'format' => 'png'],
        ];
        $bekommen = [];

        $neu = SammlungenViewModel::bilderErsetzen($dateien, static function (array $bilder) use (&$bekommen): array {
            $bekommen = array_column($bilder, 'pfad');

            return array_map(static fn (array $b): array => $b + ['exif' => ['beschreibung' => 'x']], $bilder);
        });

        self::assertSame(['b.jpg', 'd.png'], $bekommen);
        self::assertSame(['a.pdf', 'b.jpg', 'c.mp4', 'd.png'], array_column($neu, 'pfad'));
        self::assertArrayNotHasKey('exif', $neu[0]);
        self::assertArrayHasKey('exif', $neu[1]);
        self::assertArrayNotHasKey('exif', $neu[2]);
        self::assertArrayHasKey('exif', $neu[3]);
    }

    public function testListeOhneBilderRuftDasAnreichernNichtAuf(): void
    {
        $dateien = [['pfad' => 'a.pdf', 'format' => 'pdf']];

        $neu = SammlungenViewModel::bilderErsetzen($dateien, static function (array $b): array {
            self::fail('Ohne Bilder gibt es nichts anzureichern.');
        });

        self::assertSame($dateien, $neu);
    }

    /**
     * Die Kachel blendet sich bei einem Ladefehler aus. Das ist nur dann
     * harmlos, wenn die Ansicht fuer alles, was kein Bild ist, einen eigenen
     * Platz hat.
     */
    public function testAnsichtFuehrtDieUebrigenDateienAlsListe(): void
    {
        $inhalt = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/partials/_detail-manuell.phtml');

        self::assertStringContainsString('_weitere-medien.phtml', $inhalt);
        self::assertStringContainsString("\$aktive['weitere']", $inhalt);
    }
}
