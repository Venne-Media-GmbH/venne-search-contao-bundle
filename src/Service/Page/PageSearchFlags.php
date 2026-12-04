<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Service\Page;

use Doctrine\DBAL\Connection;

/**
 * „Seite nicht durchsuchen" gibt es in Contao in zwei Generationen:
 *
 *   - 4.13 bis 5.5: tl_page.noSearch      — '1' / 1 = nicht durchsuchen
 *                   (4.13: char(1) ''/'1', 5.x: tinyint(1) 0/1)
 *   - ab 5.6:       tl_page.searchIndexer — '' | 'always_index' | 'never_index'
 *
 * Contaos Migration Version506 übernimmt noSearch=1 als never_index, lässt
 * die alte Spalte aber bis zu einem Schema-Update mit Löschungen stehen —
 * mit eingefrorenem Stand, weil der Core sie nicht mehr pflegt (FFA: beide
 * Spalten vorhanden). Deshalb gilt: Gibt es searchIndexer, entscheidet NUR
 * searchIndexer. noSearch zählt nur dort, wo searchIndexer fehlt.
 *
 * `always_index` hat im Core Vorrang vor robots=noindex
 * (SearchIndexListener: „The searchIndexer setting has priority over robots
 * tag") — das übernehmen wir für die Robots-Prüfung.
 */
final class PageSearchFlags
{
    public const COLUMN_LEGACY = 'noSearch';
    public const COLUMN_INDEXER = 'searchIndexer';
    public const NEVER_INDEX = 'never_index';
    public const ALWAYS_INDEX = 'always_index';

    /**
     * Steht die Seite SELBST auf „nicht durchsuchen"? (Vererbung über die
     * Hierarchie macht der PageSearchabilityResolver.)
     *
     * @param array<string,mixed> $row tl_page-Zeile (SELECT * oder mit den Flag-Spalten)
     */
    public static function isExcluded(array $row): bool
    {
        if (\array_key_exists(self::COLUMN_INDEXER, $row)) {
            return (string) $row[self::COLUMN_INDEXER] === self::NEVER_INDEX;
        }

        return (string) ($row[self::COLUMN_LEGACY] ?? '') === '1';
    }

    /**
     * robots enthält noindex und die Seite ist nicht auf „immer indexieren"
     * gestellt (Contao 5.6+).
     *
     * @param array<string,mixed> $row
     */
    public static function isBlockedByRobots(array $row): bool
    {
        $robots = (string) ($row['robots'] ?? '');
        if ($robots === '' || stripos($robots, 'noindex') === false) {
            return false;
        }

        return (string) ($row[self::COLUMN_INDEXER] ?? '') !== self::ALWAYS_INDEX;
    }

    /**
     * Welche der beiden Flag-Spalten hat tl_page in dieser Installation?
     * Contao läuft nur auf MySQL/MariaDB, SHOW COLUMNS ist dort billig.
     *
     * @return array<string,string> Spaltenname => Spaltentyp (klein), searchIndexer zuerst
     */
    public static function existingColumns(Connection $db): array
    {
        try {
            $rows = $db->fetchAllAssociative('SHOW COLUMNS FROM tl_page');
        } catch (\Throwable) {
            return [];
        }

        $types = [];
        foreach ($rows as $r) {
            $name = (string) ($r['Field'] ?? $r['field'] ?? '');
            $types[strtolower($name)] = strtolower((string) ($r['Type'] ?? $r['type'] ?? ''));
        }

        $result = [];
        foreach ([self::COLUMN_INDEXER, self::COLUMN_LEGACY] as $column) {
            if (isset($types[strtolower($column)])) {
                $result[$column] = $types[strtolower($column)];
            }
        }

        return $result;
    }

    /**
     * SQL-Bedingung „Seite selbst steht nicht auf ‚nicht durchsuchen'" für
     * die vorhandenen Spalten. Leerer String, wenn es keine Flag-Spalte gibt.
     *
     * @param array<string,string> $columns aus existingColumns()
     */
    public static function sqlNotExcluded(array $columns): string
    {
        if (isset($columns[self::COLUMN_INDEXER])) {
            return "(searchIndexer IS NULL OR searchIndexer <> '" . self::NEVER_INDEX . "')";
        }
        if (isset($columns[self::COLUMN_LEGACY])) {
            return "(noSearch IS NULL OR noSearch = '' OR noSearch = '0')";
        }

        return '';
    }

    /**
     * SQL-Bedingung „robots blockiert nicht" — inklusive „immer indexieren".
     *
     * @param array<string,string> $columns aus existingColumns()
     */
    public static function sqlNotBlockedByRobots(array $columns): string
    {
        $sql = "robots = '' OR robots IS NULL OR robots NOT LIKE '%noindex%'";
        if (isset($columns[self::COLUMN_INDEXER])) {
            $sql .= " OR searchIndexer = '" . self::ALWAYS_INDEX . "'";
        }

        return '(' . $sql . ')';
    }

    /**
     * Werte für den Lupen-Schalter: alle vorhandenen Flag-Spalten im
     * jeweils passenden Typ, damit sie konsistent bleiben. noSearch ist in
     * Contao 5.0–5.5 tinyint — dort ist '' im Strict-Mode ein SQL-Fehler.
     *
     * @param array<string,string> $columns aus existingColumns()
     *
     * @return array<string,int|string>
     */
    public static function valuesFor(array $columns, bool $excluded): array
    {
        $values = [];
        if (isset($columns[self::COLUMN_INDEXER])) {
            $values[self::COLUMN_INDEXER] = $excluded ? self::NEVER_INDEX : '';
        }
        if (isset($columns[self::COLUMN_LEGACY])) {
            $isInteger = preg_match('/^(tiny|small|medium|big)?int|^bool/', $columns[self::COLUMN_LEGACY]) === 1;
            $values[self::COLUMN_LEGACY] = $isInteger ? ($excluded ? 1 : 0) : ($excluded ? '1' : '');
        }

        return $values;
    }
}
