<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use VenneMedia\VenneSearchContaoBundle\Service\Page\PageSearchFlags;

/**
 * „Nicht durchsuchen" über alle Contao-Generationen:
 *   4.13      noSearch char(1)    ''/'1'
 *   5.0–5.5   noSearch tinyint(1) 0/1
 *   5.6+      searchIndexer       ''/'always_index'/'never_index'
 *   5.6+ aus Update (FFA): beide Spalten, noSearch eingefroren
 */
final class PageSearchFlagsTest extends TestCase
{
    private const COLS_413 = ['noSearch' => 'char(1)'];
    private const COLS_53 = ['noSearch' => 'tinyint(1)'];
    private const COLS_57 = ['searchIndexer' => 'varchar(32)'];
    private const COLS_UPGRADED = ['searchIndexer' => 'varchar(32)', 'noSearch' => 'char(1)'];

    public function testLegacyNoSearchFlag(): void
    {
        self::assertTrue(PageSearchFlags::isExcluded(['noSearch' => '1']));
        self::assertTrue(PageSearchFlags::isExcluded(['noSearch' => 1]));
        self::assertFalse(PageSearchFlags::isExcluded(['noSearch' => '']));
        self::assertFalse(PageSearchFlags::isExcluded(['noSearch' => 0]));
        self::assertFalse(PageSearchFlags::isExcluded(['noSearch' => '0']));
        self::assertFalse(PageSearchFlags::isExcluded([]));
    }

    public function testSearchIndexerNeverIndex(): void
    {
        self::assertTrue(PageSearchFlags::isExcluded(['searchIndexer' => 'never_index']));
        self::assertFalse(PageSearchFlags::isExcluded(['searchIndexer' => '']));
        self::assertFalse(PageSearchFlags::isExcluded(['searchIndexer' => 'always_index']));
    }

    public function testSearchIndexerWinsOverStaleNoSearch(): void
    {
        // Aktualisierte Installation: Redakteur hat in 5.7 „nie indexieren"
        // wieder entfernt, die alte noSearch-Spalte steht noch auf 1.
        self::assertFalse(PageSearchFlags::isExcluded(['noSearch' => '1', 'searchIndexer' => '']));
        // Umgekehrt: in 5.7 neu ausgeschlossen, noSearch nie gepflegt.
        self::assertTrue(PageSearchFlags::isExcluded(['noSearch' => '', 'searchIndexer' => 'never_index']));
    }

    public function testRobotsNoindexBlocksUnlessAlwaysIndex(): void
    {
        self::assertFalse(PageSearchFlags::isBlockedByRobots(['robots' => '']));
        self::assertFalse(PageSearchFlags::isBlockedByRobots(['robots' => 'index,follow']));
        self::assertTrue(PageSearchFlags::isBlockedByRobots(['robots' => 'noindex,follow']));
        self::assertTrue(PageSearchFlags::isBlockedByRobots(['robots' => 'NOINDEX,nofollow', 'noSearch' => '']));
        self::assertTrue(PageSearchFlags::isBlockedByRobots(['robots' => 'noindex,follow', 'searchIndexer' => '']));
        self::assertFalse(PageSearchFlags::isBlockedByRobots(['robots' => 'noindex,follow', 'searchIndexer' => 'always_index']));
    }

    public function testToggleValuesMatchColumnTypes(): void
    {
        self::assertSame(['noSearch' => '1'], PageSearchFlags::valuesFor(self::COLS_413, true));
        self::assertSame(['noSearch' => ''], PageSearchFlags::valuesFor(self::COLS_413, false));

        // tinyint: '' wäre im Strict-Mode ein SQL-Fehler (1366).
        self::assertSame(['noSearch' => 1], PageSearchFlags::valuesFor(self::COLS_53, true));
        self::assertSame(['noSearch' => 0], PageSearchFlags::valuesFor(self::COLS_53, false));
        self::assertSame(['noSearch' => 0], PageSearchFlags::valuesFor(['noSearch' => 'tinyint'], false));
        self::assertSame(['noSearch' => 0], PageSearchFlags::valuesFor(['noSearch' => 'boolean'], false));

        self::assertSame(['searchIndexer' => 'never_index'], PageSearchFlags::valuesFor(self::COLS_57, true));
        self::assertSame(['searchIndexer' => ''], PageSearchFlags::valuesFor(self::COLS_57, false));

        self::assertSame(
            ['searchIndexer' => 'never_index', 'noSearch' => '1'],
            PageSearchFlags::valuesFor(self::COLS_UPGRADED, true),
        );
        self::assertSame(
            ['searchIndexer' => '', 'noSearch' => ''],
            PageSearchFlags::valuesFor(self::COLS_UPGRADED, false),
        );
        self::assertSame([], PageSearchFlags::valuesFor([], true));
    }

    public function testToggleValuesRoundTrip(): void
    {
        foreach ([self::COLS_413, self::COLS_53, self::COLS_57, self::COLS_UPGRADED] as $cols) {
            self::assertTrue(PageSearchFlags::isExcluded(PageSearchFlags::valuesFor($cols, true)));
            self::assertFalse(PageSearchFlags::isExcluded(PageSearchFlags::valuesFor($cols, false)));
        }
    }

    public function testExistingColumnsReadsShowColumns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAllAssociative')->with('SHOW COLUMNS FROM tl_page')->willReturn([
            ['Field' => 'id', 'Type' => 'int unsigned'],
            ['Field' => 'noSearch', 'Type' => 'char(1)'],
            ['Field' => 'robots', 'Type' => 'varchar(32)'],
            ['Field' => 'searchIndexer', 'Type' => 'varchar(32)'],
        ]);
        self::assertSame(
            ['searchIndexer' => 'varchar(32)', 'noSearch' => 'char(1)'],
            PageSearchFlags::existingColumns($db),
        );

        $db53 = $this->createMock(Connection::class);
        $db53->method('fetchAllAssociative')->willReturn([['Field' => 'noSearch', 'Type' => 'TINYINT(1)']]);
        self::assertSame(['noSearch' => 'tinyint(1)'], PageSearchFlags::existingColumns($db53));

        $broken = $this->createMock(Connection::class);
        $broken->method('fetchAllAssociative')->willThrowException(new \RuntimeException('no table'));
        self::assertSame([], PageSearchFlags::existingColumns($broken));
    }

    public function testSqlConditions(): void
    {
        self::assertSame("(noSearch IS NULL OR noSearch = '' OR noSearch = '0')", PageSearchFlags::sqlNotExcluded(self::COLS_413));
        self::assertSame("(searchIndexer IS NULL OR searchIndexer <> 'never_index')", PageSearchFlags::sqlNotExcluded(self::COLS_57));
        // Beide Spalten: nur searchIndexer zählt.
        self::assertSame("(searchIndexer IS NULL OR searchIndexer <> 'never_index')", PageSearchFlags::sqlNotExcluded(self::COLS_UPGRADED));
        self::assertSame('', PageSearchFlags::sqlNotExcluded([]));

        self::assertStringNotContainsString('always_index', PageSearchFlags::sqlNotBlockedByRobots(self::COLS_413));
        self::assertStringContainsString("OR searchIndexer = 'always_index'", PageSearchFlags::sqlNotBlockedByRobots(self::COLS_57));
    }
}
