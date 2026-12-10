<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VenneMedia\VenneSearchContaoBundle\Service\Tag\TagRepository;

/**
 * Ticket 3600: Ein Tag „Verwendung," (Komma als Trenner mitgetippt) belegte
 * den Slug „verwendung". Danach landete jede Eingabe „Verwendung" bei diesem
 * Tag. Trenner und überzählige Leerzeichen gehören nicht ins Label.
 */
final class TagLabelNormalizeTest extends TestCase
{
    /**
     * @dataProvider provideLabels
     */
    public function testNormalizeLabel(string $input, string $expected): void
    {
        self::assertSame($expected, TagRepository::normalizeLabel($input));
    }

    /** @return iterable<string, array{string,string}> */
    public static function provideLabels(): iterable
    {
        yield 'Komma am Ende' => ['Verwendung,', 'Verwendung'];
        yield 'Semikolon am Ende' => ['Verwendung;', 'Verwendung'];
        yield 'Trenner und Leerzeichen gemischt' => [' , Verwendung ,; ', 'Verwendung'];
        yield 'Leerzeichen innen zusammenfassen' => ["Verwendung   Referenzmittel\tfür  Kurzfilme", 'Verwendung Referenzmittel für Kurzfilme'];
        yield 'Komma innen bleibt' => ['Autor*innen, Regisseur*innen', 'Autor*innen, Regisseur*innen'];
        yield 'Punkt am Ende bleibt (Abkürzung)' => ['D.2 Richtlinie Verwendung f. Langfilme', 'D.2 Richtlinie Verwendung f. Langfilme'];
        yield 'Klammer am Ende bleibt' => ['Langfilme (Autor*innen)', 'Langfilme (Autor*innen)'];
        yield 'nur Trenner' => [', ;', ''];
        yield 'leer' => ['', ''];
    }
}
