<?php

declare(strict_types=1);

namespace VenneMedia\VenneSearchContaoBundle\Service\Indexer;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use VenneMedia\VenneSearchContaoBundle\Service\Locale\FileLocaleDetector;
use VenneMedia\VenneSearchContaoBundle\Service\Page\PageSearchabilityResolver;
use VenneMedia\VenneSearchContaoBundle\Service\Page\PageSearchFlags;
use VenneMedia\VenneSearchContaoBundle\Service\Pdf\PdfExtractor;
use VenneMedia\VenneSearchContaoBundle\Service\Permission\PermissionResolver;
use VenneMedia\VenneSearchContaoBundle\Service\Settings\SettingsConfig;
use VenneMedia\VenneSearchContaoBundle\Service\Settings\SettingsRepository;
use VenneMedia\VenneSearchContaoBundle\Service\Tag\TagRepository;
use VenneMedia\VenneSearchContaoBundle\Service\Text\TextNormalizer;

/**
 * Indexiert einzelne Pages oder Files synchron — wird von den Contao-Hooks
 * (PageSave, FileUpload, FileDelete) direkt aufgerufen, ohne Messenger-Worker.
 *
 * Wird auch vom ReindexStreamController genutzt — DRY.
 */
final class LivePageIndexer
{
    public function __construct(
        private readonly Connection $db,
        private readonly DocumentIndexer $indexer,
        private readonly TextNormalizer $normalizer,
        private readonly PdfExtractor $pdfExtractor,
        private readonly SettingsRepository $settings,
        private readonly PermissionResolver $permissions,
        private readonly FileLocaleDetector $localeDetector,
        private readonly TagRepository $tags,
        private readonly LoggerInterface $logger = new NullLogger(),
        // v2.2.0: noSearch-Vererbung. Optional, damit ein alter Container-
        // Cache ohne den Service den Live-Indexer nicht killt.
        private readonly ?PageSearchabilityResolver $searchability = null,
    ) {
    }

    /**
     * Indexiert eine Page komplett (inklusive aller Articles und Content-Elements).
     * Findet die Page via DB-Read, baut SearchDocument, schreibt's nach Meilisearch.
     */
    public function indexPage(int $pageId): void
    {
        if (!$this->settings->isConfigured()) {
            return;
        }

        try {
            $config = $this->settings->load();
        } catch (\Throwable) {
            return;
        }

        $pageRow = $this->db->fetchAssociative('SELECT * FROM tl_page WHERE id = ?', [$pageId]);
        if (!$pageRow) {
            return;
        }

        // v2.2.0: Root-Pages werden selbst nie indexiert, ihre Flags gelten
        // aber für den ganzen Baum: Root unveröffentlicht (Contao:
        // !rootIsPublic → 404 für alle Unterseiten) oder Root noSearch=1 →
        // alle Nachfahren aus dem Index. Damit räumt z.B.
        // `venne-search:reindex-page <rootId>` einen alten Zweig komplett ab.
        if ((string) ($pageRow['type'] ?? '') === 'root') {
            $rootUnpublished = (string) ($pageRow['published'] ?? '') !== '1';
            $rootNoSearch = PageSearchFlags::isExcluded($pageRow);
            if ($rootUnpublished || $rootNoSearch) {
                $this->deletePageTree($pageId, $config);
            }
            return;
        }

        // Nur publizierte Pages werden indexiert. Doctrine DBAL kann je nach
        // MySQL-Version int(1) oder string('1') zurückliefern, also tolerant
        // casten — sonst greift der String-Strict-Vergleich nicht.
        if ((string) ($pageRow['published'] ?? '') !== '1') {
            $this->deletePageEverywhere($pageId, $config);
            return;
        }

        // Nur Page-Typen die wir indexieren
        $type = (string) ($pageRow['type'] ?? '');
        if (!\in_array($type, ['regular', 'forward', 'redirect'], true)) {
            return;
        }

        // Robots-Tag respektieren: noindex → aus Index raus
        // Contao 5.6+ „immer indexieren" hat Vorrang vor noindex.
        if (PageSearchFlags::isBlockedByRobots($pageRow)) {
            $this->deletePageEverywhere($pageId, $config);
            return;
        }
        // „Nicht durchsuchen": noSearch (4.13–5.5) bzw.
        // searchIndexer=never_index (5.6+), siehe PageSearchFlags.
        // v2.2.0: Wird eine Seite auf noSearch gestellt, fliegt der ganze
        // Zweig raus — die Unterseiten erben das Flag (siehe
        // PageSearchabilityResolver). Löschen ist billig, deshalb hier
        // synchron; das Re-Enable eines Zweigs macht der Lupen-Toggle bzw.
        // der nächste Full-Reindex.
        if (PageSearchFlags::isExcluded($pageRow)) {
            $this->deletePageTree($pageId, $config);
            return;
        }
        // v2.2.0: Vorfahre noSearch=1 oder Root unveröffentlicht → nicht
        // indexieren, ggf. vorhandenes Doc entfernen.
        if ($this->searchability !== null && $this->searchability->excludedReason($pageId) !== null) {
            $this->deletePageTree($pageId, $config);
            return;
        }
        // v2.1.0: hide-Flag respektieren wenn das Setting deaktiviert ist —
        // versteckte Seiten werden auch beim Live-Index-Trigger entfernt.
        if (!$config->indexHiddenPages && (string) ($pageRow['hide'] ?? '') === '1') {
            $this->deletePageEverywhere($pageId, $config);
            return;
        }

        // Permission-Check + Mode-Filter — wenn die Page laut Modus
        // nicht indexiert werden darf, löschen wir sie auch direkt aus
        // dem Index (falls sie da noch ist) und brechen ab. So bleibt
        // der Index automatisch konsistent wenn der User eine Page
        // nachträglich auf protected umstellt.
        $perm = $this->permissions->resolvePagePermissions($pageId);
        $alias = (string) ($pageRow['alias'] ?? '');
        $logicalPath = 'tl_page/' . ($alias !== '' ? $alias : (string) $pageId);
        if ($this->shouldSkipForPermission('page', $logicalPath, $perm['isProtected'], $config)) {
            $this->deletePageEverywhere($pageId, $config);
            return;
        }

        // Title/Pagetitle/Article/Content alles durch den Insert-Tag-Stripper
        // jagen — sonst landen rohe „{{file::...}}"/„{{link::42}}"-Tags im
        // Index und werden im Frontend als haesslicher Text gerendert.
        $rawTitle = (string) ($pageRow['pageTitle'] ?: ($pageRow['title'] ?? ''));
        $cleanTitle = $this->stripInsertTags($rawTitle);

        $contentParts = [
            $cleanTitle,
            $this->stripInsertTags((string) ($pageRow['description'] ?? '')),
            $this->stripInsertTags((string) ($pageRow['keywords'] ?? '')),
        ];

        $articles = $this->db->fetchAllAssociative(
            "SELECT id, title, teaser FROM tl_article WHERE pid = ? AND inColumn = 'main' AND published = '1'",
            [$pageId]
        );

        foreach ($articles as $article) {
            $contentParts[] = $this->stripInsertTags((string) ($article['title'] ?? ''));
            $contentParts[] = $this->stripInsertTags((string) ($article['teaser'] ?? ''));
            $elements = $this->db->fetchAllAssociative(
                "SELECT headline, text FROM tl_content WHERE pid = ? AND ptable = 'tl_article' AND invisible = '' ORDER BY sorting",
                [(int) $article['id']]
            );
            foreach ($elements as $el) {
                $contentParts[] = $this->stripInsertTags($this->extractHeadlineText((string) ($el['headline'] ?? '')));
                $contentParts[] = $this->stripInsertTags(strip_tags((string) ($el['text'] ?? '')));
            }
        }

        $rawContent = implode(' ', array_filter($contentParts));
        $normalizedContent = $this->normalizer->normalize($rawContent);

        // Echte Frontend-URL via Contao-PageModel — inkl. URL-Suffix (.html),
        // Sprach-Prefix, Tree-Pfad. Fallback auf simple alias-URL bei Fehler.
        $url = $this->resolvePageUrl($pageId, (string) ($pageRow['alias'] ?? ''));

        // v2.0.0: Tag-System bevorzugt (Slug+Label = searchable); Fallback Legacy.
        // v2.1.0: Boost = max(boost) aller zugewiesenen Tags → SearchDocument.weight.
        $tagObjects = $this->tags->tagsForTarget('page', (string) $pageId);
        $tags = [];
        $weight = 1.0;
        foreach ($tagObjects as $t) {
            $tags[] = $t['slug'];
            if ($t['label'] !== '' && $t['label'] !== $t['slug']) {
                $tags[] = $t['label'];
            }
            $tagBoost = (float) ($t['boost'] ?? 1.0);
            if ($tagBoost > $weight) {
                $weight = $tagBoost;
            }
        }
        if ($tags === []) {
            $tags = array_values(array_filter(array_map('trim', explode(',', (string) ($pageRow['keywords'] ?? '')))));
        }
        $tags = array_values(array_unique($tags));

        $doc = new SearchDocument(
            id: 'page-'.$pageId,
            type: 'page',
            locale: (string) ($pageRow['language'] ?: 'de'),
            title: $cleanTitle !== '' ? $cleanTitle : (string) ($pageRow['title'] ?? ''),
            url: $url,
            content: $normalizedContent,
            tags: $tags,
            publishedAt: !empty($pageRow['start']) ? (int) $pageRow['start'] : (int) ($pageRow['tstamp'] ?? 0),
            weight: $weight,
            isProtected: $perm['isProtected'],
            allowedGroups: $perm['allowedGroups'],
            coverUrl: $this->resolvePageCoverUrl($pageId),
            contentType: 'page',
        );

        try {
            $this->indexer->upsert($doc);
        } catch (\Throwable $e) {
            $this->logger->warning('venne_search.live.page_index_failed', [
                'pageId' => $pageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Findet die Parent-Page einer Article/Content-ID und indexiert sie neu.
     */
    public function indexFromArticleOrContent(string $table, int $id): void
    {
        $pageId = match ($table) {
            'tl_page' => $id,
            'tl_article' => (int) ($this->db->fetchOne('SELECT pid FROM tl_article WHERE id = ?', [$id]) ?: 0),
            'tl_content' => $this->resolvePageIdFromContent($id),
            default => 0,
        };

        if ($pageId > 0) {
            $this->indexPage($pageId);
        }
    }

    private function resolvePageIdFromContent(int $contentId): int
    {
        $content = $this->db->fetchAssociative('SELECT pid, ptable FROM tl_content WHERE id = ?', [$contentId]);
        if (!$content || ($content['ptable'] ?? 'tl_article') !== 'tl_article') {
            return 0;
        }
        return (int) ($this->db->fetchOne('SELECT pid FROM tl_article WHERE id = ?', [(int) $content['pid']]) ?: 0);
    }

    /**
     * Indexiert eine Datei aus tl_files (z.B. nach Upload). Pfad relativ zur
     * Contao-files/-Wurzel.
     */
    public function indexFile(string $relativePath, string $projectDir, ?string $uuidBin = null): void
    {
        if (!$this->settings->isConfigured()) {
            return;
        }

        $config = $this->settings->load();
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));

        $supportedExt = ['pdf', 'txt', 'md', 'docx', 'odt', 'rtf'];
        if (!\in_array($extension, $supportedExt, true)) {
            return;
        }
        // index_pdfs ist seit v0.3.0 ein Master-Toggle für ALLE Files.
        if (!$config->indexPdfs) {
            return;
        }

        // Permission-Check (siehe indexPage()).
        $perm = $this->permissions->resolveFilePermissions($relativePath);
        if ($this->shouldSkipForPermission('file', $relativePath, $perm['isProtected'], $config)) {
            $this->deleteFile($uuidBin, $relativePath);
            return;
        }

        $absolute = rtrim($projectDir, '/').'/'.$relativePath;
        if (!is_file($absolute) || !is_readable($absolute)) {
            return;
        }

        $text = match ($extension) {
            'pdf' => $this->pdfExtractor->extract($absolute, $config->maxFileSizeMb)->text,
            'txt', 'md' => (string) file_get_contents($absolute),
            default => '',
        };

        if ($text === '') {
            return;
        }

        $docId = $uuidBin !== null && $uuidBin !== ''
            ? 'file-'.bin2hex($uuidBin)
            : 'file-path-'.md5($relativePath);

        $locale = $this->localeDetector->detect($relativePath, $config);

        $tagObjects = $this->tags->tagsForTarget('file', $relativePath);
        $fileTags = [];
        // v2.1.0: Boost = max(boost) aller zugewiesenen Tags.
        $weight = 1.0;
        foreach ($tagObjects as $t) {
            $fileTags[] = $t['slug'];
            if ($t['label'] !== '' && $t['label'] !== $t['slug']) {
                $fileTags[] = $t['label'];
            }
            $tagBoost = (float) ($t['boost'] ?? 1.0);
            if ($tagBoost > $weight) {
                $weight = $tagBoost;
            }
        }
        $fileTags[] = $extension;
        $fileTags = array_values(array_unique(array_filter($fileTags)));

        // v2.1.0: Datei-Titel und ALT-Text aus tl_files.meta.
        $meta = $this->extractFileMeta($relativePath, $locale, $config->enabledLocales);
        $title = $meta['title'] !== ''
            ? $meta['title']
            : $this->humanizeFilename(pathinfo($relativePath, PATHINFO_FILENAME));

        $doc = new SearchDocument(
            id: $docId,
            type: 'file',
            locale: $locale,
            title: $title,
            url: '/'.$relativePath,
            content: $this->normalizer->normalize($text),
            tags: $fileTags,
            weight: $weight,
            isProtected: $perm['isProtected'],
            allowedGroups: $perm['allowedGroups'],
            altText: $meta['alt'],
        );

        try {
            $this->indexer->upsert($doc);
        } catch (\Throwable $e) {
            $this->logger->warning('venne_search.live.file_index_failed', [
                'path' => $relativePath,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function deletePage(int $pageId, string $locale = 'de'): void
    {
        try {
            $this->indexer->delete('page-'.$pageId, $locale);
        } catch (\Throwable) {
        }
    }

    /**
     * Löscht eine Page UND alle Nachfahren aus allen aktiven Locale-Indexen.
     * Pages tragen ihre Locale nicht selbst (nur die Root), deshalb gehen
     * wir über alle enabledLocales — ein Delete auf eine nicht vorhandene
     * ID ist in Meilisearch ein No-Op.
     */
    public function deletePageTree(int $pageId, SettingsConfig $config): void
    {
        $ids = [$pageId];
        if ($this->searchability !== null) {
            $ids = array_merge($ids, $this->searchability->descendantIds($pageId));
        }
        foreach ($ids as $id) {
            $this->deletePageEverywhere($id, $config);
        }
    }

    /**
     * Löscht EINE Page aus allen aktiven Locale-Indexen. Vorher lief das
     * über `tl_page.language ?: 'de'` — language ist aber nur auf Root-Pages
     * gesetzt, d.h. Unterseiten im en-Index wurden nie getroffen (FFA:
     * page-6/page-7 blieben im en-Index haengen).
     */
    public function deletePageEverywhere(int $pageId, SettingsConfig $config): void
    {
        $locales = $config->enabledLocales !== [] ? $config->enabledLocales : ['de'];
        foreach ($locales as $locale) {
            $this->deletePage($pageId, $locale);
        }
    }

    public function deleteFile(?string $uuidBin, string $relativePath, string $locale = 'de'): void
    {
        $docId = $uuidBin !== null && $uuidBin !== ''
            ? 'file-'.bin2hex($uuidBin)
            : 'file-path-'.md5($relativePath);
        try {
            $this->indexer->delete($docId, $locale);
        } catch (\Throwable) {
        }
    }

    /**
     * Spiegelt die Modus-Logik aus IndexableItemProcessor und ReindexCatalog.
     */
    private function shouldSkipForPermission(string $type, string $logicalPath, bool $isProtected, SettingsConfig $config): bool
    {
        if ($this->permissions->isPathExcluded($logicalPath, $config->excludedPaths)) {
            return true;
        }
        switch ($config->indexMode) {
            case SettingsConfig::MODE_PUBLIC_ONLY:
                return $isProtected;
            case SettingsConfig::MODE_WITH_PROTECTED:
            case SettingsConfig::MODE_BLACKLIST:
                return false;
            case SettingsConfig::MODE_WHITELIST:
                return !$this->permissions->isPathExcluded($logicalPath, $config->includedPaths);
            default:
                return true;
        }
    }

    private function extractHeadlineText(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (str_starts_with($raw, 'a:')) {
            $data = @unserialize($raw, ['allowed_classes' => false]);
            if (\is_array($data) && isset($data['value'])) {
                return strip_tags((string) $data['value']);
            }
        }
        return strip_tags($raw);
    }

    private function humanizeFilename(string $filename): string
    {
        $cleaned = preg_replace('/[-_]+/', ' ', $filename) ?? $filename;
        return ucwords(mb_strtolower(trim($cleaned)));
    }

    /**
     * Entfernt Contao-Insert-Tags wie {{file::...}}, {{link::42}}, {{date::...}} etc.
     * aus Indexier-Inputs. Wir loesen sie NICHT auf — beim Indexieren gibt es
     * keinen Request-Kontext (kein FrontendUser, kein Page-Model im Scope),
     * und Tags wie {{file::scripte/foo.php}} liefern eh nichts Sinnvolles
     * fuer den Volltext-Index. Doppel-geschachtelte Tags werden iterativ entfernt.
     */
    private function stripInsertTags(string $input): string
    {
        if ($input === '' || strpos($input, '{{') === false) {
            return $input;
        }
        $prev = '';
        $current = $input;
        // Iterativ, weil Insert-Tags geschachtelt sein koennen.
        // Limit auf 5 Runden — sollte fuer alle realen Faelle reichen.
        for ($i = 0; $i < 5 && $prev !== $current; $i++) {
            $prev = $current;
            $current = preg_replace('/\{\{[^{}]+\}\}/', '', $current) ?? $current;
        }
        return trim(preg_replace('/\s+/', ' ', $current) ?? $current);
    }

    /**
     * Liest Title + ALT-Text aus tl_files.meta. Locale-Auswahl: erst exakter
     * Locale-Match, dann enabledLocales-Reihenfolge, dann erster verfügbarer.
     * Format ist serialisiertes PHP-Array (Contao 4.x) oder JSON (Contao 5.x).
     *
     * @param list<string> $enabledLocales
     * @return array{title:string, alt:string}
     */
    private function extractFileMeta(string $relativePath, string $locale, array $enabledLocales): array
    {
        $empty = ['title' => '', 'alt' => ''];

        try {
            $row = $this->db->fetchAssociative(
                'SELECT meta FROM tl_files WHERE path = ?',
                [ltrim($relativePath, '/')],
            );
        } catch (\Throwable) {
            return $empty;
        }
        if (!\is_array($row) || empty($row['meta'])) {
            return $empty;
        }

        $raw = (string) $row['meta'];
        $decoded = null;
        if ($raw !== '' && ($raw[0] === 'a' || $raw[0] === 's' || $raw[0] === 'b')) {
            $decoded = @unserialize($raw, ['allowed_classes' => false]);
        }
        if (!\is_array($decoded)) {
            $jsonDecoded = json_decode($raw, true);
            if (\is_array($jsonDecoded)) {
                $decoded = $jsonDecoded;
            }
        }
        if (!\is_array($decoded)) {
            return $empty;
        }

        $candidates = array_unique(array_filter(array_merge([$locale], $enabledLocales)));
        $entry = null;
        foreach ($candidates as $loc) {
            if (isset($decoded[$loc]) && \is_array($decoded[$loc])) {
                $entry = $decoded[$loc];
                break;
            }
        }
        if ($entry === null) {
            foreach ($decoded as $value) {
                if (\is_array($value)) {
                    $entry = $value;
                    break;
                }
            }
        }
        if (!\is_array($entry)) {
            return $empty;
        }

        return [
            'title' => mb_substr(trim(strip_tags((string) ($entry['title'] ?? ''))), 0, 255),
            'alt' => mb_substr(trim(strip_tags((string) ($entry['alt'] ?? ''))), 0, 500),
        ];
    }

    /**
     * Drei-Stufen-URL-Generierung: ContentUrlGenerator (5.3+), PageModel::getFrontendUrl
     * (4.13 / 5.0-5.2), Fallback aus DB.
     */
    private function resolvePageUrl(int $pageId, string $aliasFallback): string
    {
        try {
            $container = \Contao\System::getContainer();
            if ($container->has('contao.routing.content_url_generator')
                && class_exists(\Contao\PageModel::class)) {
                $page = \Contao\PageModel::findWithDetails($pageId);
                if ($page !== null) {
                    $generator = $container->get('contao.routing.content_url_generator');
                    $url = $generator->generate(
                        $page,
                        [],
                        \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_PATH
                    );
                    if (\is_string($url) && $url !== '') {
                        return $this->stripHost($url);
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (class_exists(\Contao\PageModel::class)) {
                $page = \Contao\PageModel::findWithDetails($pageId);
                if ($page !== null) {
                    /** @phpstan-ignore-next-line — getFrontendUrl ist auf 4.13 deprecated, aber funktional */
                    $url = @$page->getFrontendUrl();
                    if (\is_string($url) && $url !== '') {
                        return $this->stripHost($url);
                    }
                }
            }
        } catch (\Throwable) {
        }

        $alias = ltrim($aliasFallback, '/');
        if ($alias === '' || $alias === 'index') {
            return '/';
        }
        return '/'.$alias.$this->resolveUrlSuffix($pageId);
    }

    private function stripHost(string $url): string
    {
        $parts = parse_url($url);
        if (\is_array($parts) && isset($parts['path'])) {
            $path = (string) $parts['path'];
            if ($path !== '' && $path[0] !== '/') {
                $path = '/' . $path;
            }
            if (isset($parts['query']) && $parts['query'] !== '') {
                $path .= '?' . $parts['query'];
            }
            return $path;
        }
        return $url !== '' && $url[0] !== '/' ? '/' . $url : $url;
    }

    /**
     * Fallback-Suffix-Resolver: nur überschreibend, wenn die Root-Page
     * urlSuffix EXPLIZIT gesetzt hat (nicht-leer). Sonst globaler Default.
     */
    private function resolveUrlSuffix(int $pageId): string
    {
        $rootSuffix = null;
        try {
            $current = $pageId;
            for ($i = 0; $i < 50 && $current > 0; $i++) {
                $row = $this->db->fetchAssociative('SELECT pid, type, urlSuffix FROM tl_page WHERE id = ?', [$current]);
                if (!\is_array($row)) {
                    break;
                }
                if (($row['type'] ?? '') === 'root') {
                    $rootSuffix = (string) ($row['urlSuffix'] ?? '');
                    break;
                }
                $current = (int) ($row['pid'] ?? 0);
            }
        } catch (\Throwable) {
        }

        if ($rootSuffix !== null && $rootSuffix !== '') {
            return $rootSuffix;
        }

        try {
            $container = \Contao\System::getContainer();
            if ($container->hasParameter('contao.url_suffix')) {
                return (string) $container->getParameter('contao.url_suffix');
            }
        } catch (\Throwable) {
        }
        return '.html';
    }

    /**
     * Identisch zu IndexableItemProcessor::resolvePageCoverUrl — siehe dort
     * für die Begründung. Unterstützt Standard-singleSRC UND RSCE-JSON-UUIDs.
     * Prio 1: OpenGraph-Bild (wenn Plugin installiert), Prio 2: singleSRC, Prio 3: RSCE.
     */
    private function resolvePageCoverUrl(int $pageId): string
    {
        // Prio 1: OpenGraph-Bild aus tl_page (numero2/opengraph3 oder
        // andere SEO-Plugins). Spaltenname wird zur Laufzeit erkannt — wir
        // probieren die gaengigen Namen durch.
        try {
            $cols = $this->ogImageColumns();
            if ($cols !== []) {
                $select = implode(', ', array_map(static fn ($c) => 'p.' . $c, $cols));
                $row = $this->db->fetchAssociative(
                    'SELECT ' . $select . ' FROM tl_page p WHERE p.id = ?',
                    [$pageId],
                );
                if (\is_array($row)) {
                    foreach ($cols as $col) {
                        $uuid = (string) ($row[$col] ?? '');
                        if ($uuid === '') {
                            continue;
                        }
                        $url = $this->lookupFileByUuidBin($uuid);
                        if ($url !== '') {
                            return $url;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            $row = $this->db->fetchAssociative(
                "SELECT c.singleSRC
                 FROM tl_content c
                 INNER JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
                 WHERE a.pid = ?
                   AND c.invisible = ''
                   AND c.type IN ('image', 'text', 'headline', 'gallery', 'hyperlink', 'accordionSingle')
                   AND c.singleSRC IS NOT NULL
                   AND c.singleSRC <> ''
                 ORDER BY a.sorting ASC, c.sorting ASC
                 LIMIT 1",
                [$pageId],
            );
            if (\is_array($row) && isset($row['singleSRC'])) {
                $url = $this->lookupFileByUuidBin((string) $row['singleSRC']);
                if ($url !== '') return $url;
            }
        } catch (\Throwable) {
        }
        // RSCE: UUID-Strings in JSON-Feld rsce_data.
        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT c.rsce_data
                 FROM tl_content c
                 INNER JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
                 WHERE a.pid = ? AND c.invisible = '' AND c.rsce_data IS NOT NULL AND c.rsce_data <> ''
                 ORDER BY a.sorting ASC, c.sorting ASC",
                [$pageId],
            );
            foreach ($rows as $r) {
                $raw = (string) ($r['rsce_data'] ?? '');
                if ($raw === '' || !preg_match_all('/\b([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\b/i', $raw, $matches)) {
                    continue;
                }
                foreach ($matches[1] as $uuidHex) {
                    $uuidBin = @hex2bin(str_replace('-', '', $uuidHex));
                    if ($uuidBin === false || \strlen($uuidBin) !== 16) continue;
                    $url = $this->lookupFileByUuidBin($uuidBin);
                    if ($url !== '') return $url;
                }
            }
        } catch (\Throwable) {
        }
        return '';
    }

    /**
     * Erkennt welche OG-Image-Spalten in tl_page existieren — verschiedene
     * SEO-Plugins benutzen unterschiedliche Namen. Cache pro Request.
     *
     * @return list<string>
     */
    private function ogImageColumns(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $candidates = [
            // numero2/contao-opengraph3
            'og_image',
            // alternative Naming-Konventionen anderer SEO-Plugins
            'og_picture', 'opengraph_image', 'opengraph_picture',
            'social_image', 'share_image', 'meta_image',
            // Contao 5 SERP / generic
            'metaImage',
        ];
        try {
            $cols = array_keys($this->db->createSchemaManager()->listTableColumns('tl_page'));
            $cached = array_values(array_filter($candidates, static fn ($c) => \in_array($c, $cols, true)));
        } catch (\Throwable) {
            $cached = [];
        }
        return $cached;
    }

    private function lookupFileByUuidBin(string $uuidBin): string
    {
        if (\strlen($uuidBin) !== 16) return '';
        try {
            $fileRow = $this->db->fetchAssociative(
                'SELECT path, extension FROM tl_files WHERE uuid = ? LIMIT 1',
                [$uuidBin],
            );
        } catch (\Throwable) {
            return '';
        }
        if (!\is_array($fileRow)) return '';
        $path = (string) ($fileRow['path'] ?? '');
        $ext = strtolower((string) ($fileRow['extension'] ?? ''));
        $imageExts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'];
        if ($path === '' || !\in_array($ext, $imageExts, true)) return '';
        return '/' . ltrim($path, '/');
    }
}
