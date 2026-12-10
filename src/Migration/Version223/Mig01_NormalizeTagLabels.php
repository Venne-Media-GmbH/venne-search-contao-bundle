<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Migration\Version223;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;
use VenneMedia\VenneSearchContaoBundle\Service\Tag\TagRepository;

/**
 * v2.2.3 / Mig01 — Tag-Labels bereinigen (Ticket 3600).
 *
 * Vor 2.2.3 konnte ein Label mit Trenner am Rand entstehen, z. B.
 * „Verwendung," (Komma mitgetippt). Der Slug ist trotzdem „verwendung",
 * also landete jede spätere Eingabe „Verwendung" bei diesem Tag und zeigte
 * „Verwendung," an. Die Migration entfernt Komma/Semikolon und doppelte
 * Leerzeichen an den Labels. Slugs bleiben unverändert, Zuweisungen auch.
 */
final class Mig01_NormalizeTagLabels extends AbstractMigration
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'Venne Search 2.2.3 — Tag-Labels ohne Komma/Semikolon am Rand';
    }

    public function shouldRun(): bool
    {
        return $this->dirtyLabels() !== [];
    }

    public function run(): MigrationResult
    {
        $dirty = $this->dirtyLabels();
        foreach ($dirty as $id => $label) {
            $this->connection->executeStatement(
                'UPDATE tl_venne_search_tag SET label = ?, tstamp = ? WHERE id = ?',
                [$label, time(), $id],
            );
        }

        return $this->createResult(true, \count($dirty) . ' Tag-Label(s) bereinigt.');
    }

    /**
     * @return array<int, string> id => bereinigtes Label
     */
    private function dirtyLabels(): array
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['tl_venne_search_tag'])) {
            return [];
        }
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, label FROM tl_venne_search_tag') as $row) {
            $label = (string) $row['label'];
            $clean = TagRepository::normalizeLabel($label);
            // Ein Label, das nur aus Trennern bestand, bleibt stehen —
            // lieber sichtbar falsch als ein leerer, unklickbarer Tag.
            if ($clean !== '' && $clean !== $label) {
                $out[(int) $row['id']] = $clean;
            }
        }

        return $out;
    }
}
