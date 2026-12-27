<?php

declare(strict_types=1);

namespace Sammlungen\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * "Zu Sammlung" in der Lightbox: Knopf und Handler muessen dieselben Felder
 * meinen. Der Handler ordnet nach dem Pfad der Datei zu; fehlt er in der
 * Anfrage, passiert nichts und die Lightbox zeigt auch keinen Fehler.
 */
final class ZuSammlungTest extends TestCase
{
    private static function datei(string $pfad): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $pfad);
    }

    public function testLightboxSchicktDenPfadMit(): void
    {
        $js    = self::datei('resources/js/sammlung-galerie.js');
        $teil  = explode("querySelectorAll('.archiv-sammlung-toggle').forEach(btn => {\n        btn.addEventListener", $js)[1] ?? '';
        $block = explode('fetch(toggleRoute', $teil)[0];

        self::assertNotSame('', $block, 'Der Klick-Block von "Zu Sammlung" wurde nicht gefunden.');

        foreach (['collection_id', 'pfad', 'aktion'] as $feld) {
            self::assertStringContainsString("body.append('{$feld}'", $block, $feld . ' fehlt in der Anfrage.');
        }
    }

    public function testHandlerPrueftDenStammbaumDerSammlung(): void
    {
        $php = self::datei('src/Http/RequestHandlers/SammlungMediumToggle.php');

        self::assertMatchesRegularExpression(
            '/findeNachId\(\$collectionId\);\s*if \(\$sammlung === null \|\| \(int\) \$sammlung->gedcom_id !== \$tree->id\(\)\)/',
            $php,
            'Eine Sammlung eines anderen Stammbaums darf nicht angenommen werden.'
        );
    }
}
