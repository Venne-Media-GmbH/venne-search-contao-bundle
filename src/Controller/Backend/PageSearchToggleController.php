<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Controller\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Search;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use VenneMedia\VenneSearchContaoBundle\Service\Indexer\DocumentIndexer;
use VenneMedia\VenneSearchContaoBundle\Service\Indexer\IndexableItemProcessor;
use VenneMedia\VenneSearchContaoBundle\Service\Page\PageSearchabilityResolver;
use VenneMedia\VenneSearchContaoBundle\Service\Page\PageSearchFlags;
use VenneMedia\VenneSearchContaoBundle\Service\Settings\SettingsRepository;

/**
 * POST /contao/venne-search/page/toggle-no-search
 * Body: { pageId: int }
 *
 * Toggle't das Contao-Standard-Feld „nicht durchsuchen" fuer die
 * uebergebene Page-ID: tl_page.noSearch (Contao 4.13–5.5) bzw.
 * tl_page.searchIndexer = never_index (Contao 5.6+). Sind beide Spalten da
 * (aktualisierte 5.6+-Installation), werden beide konsistent geschrieben —
 * siehe PageSearchFlags. Erfolgt der Wechsel auf "nicht suchbar", wird die
 * Page sofort aus dem Meilisearch-Index entfernt — ohne diesen Schritt
 * wuerde sie bis zum naechsten Full-Reindex weiter gefunden werden — und,
 * wie beim Speichern im Seiten-Formular, aus Contaos eigenem Suchindex
 * (tl_search). Erfolgt der Wechsel zurueck, wird sie sofort reindexiert.
 *
 * v2.2.0: Das Flag wirkt auf den ganzen ZWEIG (PageSearchabilityResolver).
 * Aus: Page + alle Nachfahren fliegen aus dem Index. An: Page + alle
 * Nachfahren, die nicht selbst (oder ueber einen anderen Vorfahren)
 * ausgeschlossen sind, werden reindexiert.
 */
final class PageSearchToggleController extends AbstractController
{
    public function __construct(
        private readonly Connection $db,
        private readonly SettingsRepository $settings,
        private readonly IndexableItemProcessor $processor,
        private readonly DocumentIndexer $indexer,
        private readonly ?PageSearchabilityResolver $searchability = null,
        private readonly ?ContaoFramework $framework = null,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->isGranted('ROLE_USER') || !$this->getUser() instanceof BackendUser) {
            return new JsonResponse(['ok' => false, 'error' => 'unauthorized'], 403);
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!\is_array($payload)) {
            return new JsonResponse(['ok' => false, 'error' => 'invalid_payload'], 400);
        }
        $pageId = (int) ($payload['pageId'] ?? 0);
        if ($pageId <= 0) {
            return new JsonResponse(['ok' => false, 'error' => 'invalid_page'], 400);
        }

        $flagColumns = PageSearchFlags::existingColumns($this->db);
        if ($flagColumns === []) {
            return new JsonResponse(['ok' => false, 'error' => 'no_search_unsupported'], 500);
        }
        $current = $this->db->fetchAssociative(
            'SELECT ' . implode(', ', array_keys($flagColumns)) . ' FROM tl_page WHERE id = :id',
            ['id' => $pageId],
        );
        if ($current === false) {
            return new JsonResponse(['ok' => false, 'error' => 'page_not_found'], 404);
        }

        $excludeNow = !PageSearchFlags::isExcluded($current);
        $next = $excludeNow ? '1' : '';
        $this->db->update(
            'tl_page',
            PageSearchFlags::valuesFor($flagColumns, $excludeNow) + ['tstamp' => time()],
            ['id' => $pageId],
        );
        if ($excludeNow) {
            $this->purgeContaoSearchIndex($pageId);
        }

        // Baum-Cache verwerfen — der Resolver hat evtl. schon vor dem Update
        // geladen (z.B. beim Rendern der Icons im selben Request).
        $this->searchability?->reset();

        // Ganzer Zweig: Page selbst + alle Nachfahren.
        $treeIds = [$pageId];
        if ($this->searchability !== null) {
            $treeIds = array_merge($treeIds, $this->searchability->descendantIds($pageId));
        }
        $affected = 0;

        // Index synchron halten: bei "nicht suchbar" loeschen, sonst reindexieren.
        try {
            $config = $this->settings->load();
            $locales = $config->enabledLocales ?: ['de'];
            if ($next === '1') {
                @set_time_limit(300);
                foreach ($treeIds as $id) {
                    $pageUrls = $this->collectPageUrlVariants($id);
                    foreach ($locales as $locale) {
                        // 1) direktes page-Dokument loeschen
                        $this->indexer->delete('page-' . $id, $locale);
                        // 2) gleichzeitig crawled-Twins entfernen — sonst bleibt
                        //    der Inhalt unter derselben URL ueber den crawled-Hit
                        //    weiter sichtbar. Beim Re-Enable rebuildet der Crawler
                        //    diese Twins beim naechsten Cron-Lauf automatisch.
                        if ($pageUrls !== []) {
                            $this->indexer->deleteByUrls($pageUrls, $locale);
                        }
                    }
                    ++$affected;
                }
            } else {
                @set_time_limit(300);
                $projectDir = (string) $this->getParameter('kernel.project_dir');
                foreach ($treeIds as $id) {
                    // Nachfahren mit eigenem noSearch (oder anderem sperrenden
                    // Vorfahren) bleiben draussen — processItem prueft das
                    // selbst und meldet skipped.
                    $res = $this->processor->processItem(
                        ['type' => 'page', 'ref' => $id, 'docId' => 'page-' . $id],
                        $config,
                        $projectDir,
                    );
                    if (($res['ok'] ?? false) && !($res['skipped'] ?? false)) {
                        ++$affected;
                    }
                }
            }
        } catch (\Throwable) {
            // Best-Effort — Toggle hat in der DB schon erfolgreich stattgefunden.
        }

        return new JsonResponse([
            'ok' => true,
            'pageId' => $pageId,
            'searchable' => $next !== '1',
            // Wie viele Pages im Zweig (inkl. der Seite selbst) betroffen waren.
            'affected' => $affected,
            'descendants' => \count($treeIds) - 1,
        ]);
    }

    /**
     * Wie Contaos PageSearchListener beim Speichern von noSearch /
     * searchIndexer im Seiten-Formular: die Seite sofort aus tl_search
     * nehmen. Der Lupen-Schalter umgeht die DCA-Callbacks, ohne diesen
     * Schritt stuende sie bis zum naechsten Seitenaufruf weiter in der
     * Contao-Suche (mod_search). Best-Effort.
     */
    private function purgeContaoSearchIndex(int $pageId): void
    {
        if ($this->framework === null) {
            return;
        }
        try {
            $urls = $this->db->fetchFirstColumn('SELECT url FROM tl_search WHERE pid = :id', ['id' => $pageId]);
            if ($urls === []) {
                return;
            }
            $this->framework->initialize();
            $search = $this->framework->getAdapter(Search::class);
            foreach ($urls as $url) {
                $search->removeEntry((string) $url);
            }
        } catch (\Throwable) {
            // Contao-Suche ist optional (tl_search kann fehlen) — der Toggle
            // selbst ist schon gespeichert.
        }
    }

    /**
     * Baut alle URL-Varianten unter denen die Page im Meili-Index liegen kann:
     *   /alias.html, https://host/alias.html, http://host/alias.html
     * Verwendet die Live-URL (Contao\PageModel) wenn verfuegbar, sonst greift
     * der Fallback auf $alias.html.
     *
     * @return string[]
     */
    private function collectPageUrlVariants(int $pageId): array
    {
        try {
            $row = $this->db->fetchAssociative('SELECT alias FROM tl_page WHERE id = :id', ['id' => $pageId]);
        } catch (\Throwable) {
            return [];
        }
        if (!\is_array($row)) {
            return [];
        }
        $alias = (string) ($row['alias'] ?? '');
        if ($alias === '') {
            return [];
        }
        $path = '/' . ltrim($alias, '/') . '.html';
        $variants = [$path];
        // Host(s) aus root-Pages — fuer FFA typischerweise www.ffa.de, ffa.de.
        try {
            $hosts = $this->db->fetchFirstColumn(
                "SELECT DISTINCT dns FROM tl_page WHERE type='root' AND dns IS NOT NULL AND dns != ''"
            );
        } catch (\Throwable) {
            $hosts = [];
        }
        foreach ($hosts as $host) {
            $host = (string) $host;
            if ($host === '') {
                continue;
            }
            $variants[] = 'https://' . $host . $path;
            $variants[] = 'http://' . $host . $path;
        }
        return array_values(array_unique($variants));
    }
}
