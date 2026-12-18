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

    public function testDokumentenlisteZeigtNurDieDokumente(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'dokument', 1, 50);

        self::assertSame([], $t['bilder']);
        self::assertSame(['notiz.md', 'urkunde.pdf', 'zettel.txt'], self::namen($t['weitere']));
        self::assertSame(3, $t['anzahl']);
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

        self::assertSame(2, $t['seite']);
        self::assertSame(['zettel.txt'], self::namen($t['weitere']));
    }

    public function testEintraegeTragenWasDieListeBraucht(): void
    {
        $t = SammlungenViewModel::manuelleAufteilen(self::pfade(), 'dokument', 1, 50);

        self::assertSame(
            ['pfad' => 'a/urkunde.pdf', 'datei' => 'urkunde.pdf', 'format' => 'pdf', 'm_id' => 'M2', 'titel' => ''],
            $t['weitere'][1]
        );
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
