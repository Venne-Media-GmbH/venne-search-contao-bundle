# Changelog

Alle nennenswerten Änderungen am Venne-Search-Contao-Bundle.

Format orientiert an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/).
Versionierung folgt [Semantic Versioning](https://semver.org/lang/de/).

## [2.2.3] — 2026-12-10

### Fixed
- **Such-Tag-Feld: „Verwendung" landete weiter bei einem anderen Tag (Ticket 3600, Nachtrag).** Ursache war ein Tag mit Label „Verwendung," — das Komma wurde als Trenner mitgetippt. Sein Slug ist trotzdem `verwendung`. Deshalb galt jede spätere Eingabe „Verwendung" als vorhandener Tag: „+ als neuen Tag anlegen" verschwand, Enter wies „Verwendung," zu, und auch das Anlegen über den Server fand per Slug wieder diesen Tag.
  - Labels werden jetzt bereinigt: Komma/Semikolon und Leerzeichen am Rand fallen weg, Leerzeichen innen werden zusammengefasst (`TagRepository::normalizeLabel`). Gilt beim Anlegen im Seiten- und Datei-Feld, in der Mehrfachzuweisung und beim Speichern in der Tag-Verwaltung.
  - Die Eingabefelder (Seiten und Dateien) bereinigen den getippten Begriff genauso, bevor sie vergleichen oder anlegen. „Verwendung," + Enter weist „Verwendung" zu.
  - Migration `Version223\Mig01_NormalizeTagLabels` bereinigt vorhandene Labels (z. B. „Verwendung," → „Verwendung"). Slugs und Zuweisungen bleiben unverändert.
- Template-Kennung auf `2.2.3`.

### Notes
- Unit-Test `TagLabelNormalizeTest`.
- Getestet im echten Backend von Contao 5.7 mit dem Tag-Stand von ffa.de („Verwendung," + langer Tag): Migration bereinigt das Label; Seiten- und Datei-Tag-Feld je 9 Fälle (Enter auf „Verwendung", „Kurzfilm," neu und vorhanden, Teilbegriff + Pfeiltaste, Neuladen, Entfernen); Tag-Verwaltung speichert „ Kurzfilm ; " als „Kurzfilm" und lehnt „, ;" mit Fehlermeldung ab.

## [2.2.2] — 2026-12-04

### Fixed
- **Contao 5.6+: „Suchindexer: Nie indizieren" wird respektiert.** Contao 5.6 hat `tl_page.noSearch` durch `tl_page.searchIndexer` ersetzt (`''` / `always_index` / `never_index`). Das Bundle las bisher nur `noSearch` — auf einer frisch installierten 5.6+ wurden ausgeschlossene Seiten trotzdem indexiert, auf aktualisierten Installationen (beide Spalten vorhanden, `noSearch` vom Core nicht mehr gepflegt) zählte ein veralteter Wert. Jetzt gilt: Gibt es `searchIndexer`, entscheidet nur diese Spalte; `noSearch` nur dort, wo sie fehlt (4.13–5.5). Betrifft Reindex-Plan, Einzel-Reindex, Live-Indexer, Vererbung im Seitenbaum und das Lupen-Icon. Neue zentrale Klasse `Service\Page\PageSearchFlags`.
- **„Immer indizieren" (Contao 5.6+) hat Vorrang vor `robots=noindex`** — wie im Contao-Core.
- **Lupen-Schalter auf Contao 5.6+:** brach auf frischen Installationen mit „no_search_unsupported" ab (keine `noSearch`-Spalte). Schreibt jetzt `searchIndexer` und, falls vorhanden, zusätzlich `noSearch` — beide Spalten bleiben konsistent.
- **Lupen-Schalter auf Contao 5.0–5.5:** Wieder-Einschalten schlug mit SQL-Fehler 1366 fehl, weil `''` in die tinyint-Spalte `noSearch` geschrieben wurde. Der Wert richtet sich jetzt nach dem Spaltentyp (4.13 char: `''`/`'1'`, 5.x tinyint: `0`/`1`).
- **Lupen-Schalter „aus" entfernt die Seite auch aus Contaos eigenem Suchindex (`tl_search`)** — wie das Speichern im Seiten-Formular. Vorher blieb sie bis zum nächsten Seitenaufruf in der Contao-Suche.

### Notes
- Getestet im echten Backend von Contao 5.7 (frisch und mit beiden Spalten wie nach einem Update) und 5.3; Datenbank-Schicht zusätzlich gegen 4.13. Unit-Tests: `PageSearchFlagsTest`.

## [2.2.1] — 2026-12-04

### Fixed
- **Such-Tag-Feld (Seiten und Dateien): verspätete Vorschlags-Antworten werden verworfen.** Kam die Antwort zu einem älteren Begriff (z. B. „Verw") erst nach der zum aktuellen („Verwendung"), zeigte die Liste die alten Vorschläge inkl. „+ „Verw" als neuen Tag anlegen" — ein Klick darauf legte den falschen Tag an. `renderSuggest()` zeigt jetzt nur Antworten, die zum aktuellen Feldinhalt passen (Nachtrag zu Ticket 3600).
- Template-Kennung (`data-vsearch-version`, HTML-Kommentar) auf `2.2.1` — stand im Release 2.2.0 noch auf `2.2.0-dev`.

### Notes
- Getestet im echten Backend von Contao 5.7 und 5.3 (Seiten- und Datei-Tags: Enter, Pfeiltasten, Klick, „Vorhandene Tags"-Leiste, Entfernen, Neuladen).

## [2.2.0] — 2026-12-04 (Cover & Type-Sort + komplettes Template-Refactor)

### Added — Template (v0.23)
- **Komplettes Layout-Refactor der Trefferliste.** Card-Style mit klarer dreizeiliger Hierarchie: Titel-Zeile (Titel + Tags + Schloss) / Meta-Zeile (Typ-Badge + Datum + Größe + URL) / Snippet (max 2 Zeilen mit `-webkit-line-clamp`).
- **Meta-Zeile:** Pro Treffer Typ-Badge (farblich passend zum Dateityp — PDF rot, DOCX blau, XLSX grün, …), Veröffentlichungsdatum (`dd.mm.yyyy`), Dateigröße (KB/MB lesbar formatiert), URL/Pfad. URL ist jetzt **sichtbar** statt nur als `title=`-Tooltip.
- **Skeleton-Loading:** 3 animierte Placeholder-Karten mit Shimmer-Effekt während des Such-Requests — kein „Suche läuft…"-Plaintext mehr.
- **Empty-State mit Tag-Vorschlägen:** Bei 0 Treffern werden bis zu 6 verfügbare Tags als klickbare Pills angezeigt („Vielleicht meinst du …") — Klick filtert die Suche auf den Tag.
- **Tag-Chips kompakt rechts neben dem Titel** (max 3 sichtbar), nicht mehr als eigene Zeile unter dem Snippet.
- **Clear-Button im Suchfeld** (X rechts), erscheint sobald Eingabe nicht leer ist.
- **Hover-Verhalten:** Card hebt sich um 1px an, dezenter Shadow in Accent-Farbe.
- **Mobile-Breakpoints (≤600px):** Kleinere Cover/Icons (44×44 statt 56×56), Snippet bis 3 Zeilen, URL ausgeblendet, Titel umbricht statt zu trunkieren, Padding reduziert.
- **`SearchDocument.file_size` + `SearchHit.fileSize`:** Dateigröße in Bytes wird beim Indexieren mitgeschrieben und im Frontend lesbar formatiert (KB/MB/GB).

### Added — PDF-Auto-Thumbnails
- **Neuer Service `PdfThumbnailGenerator`:** Generiert pro PDF ein JPG-Thumbnail der ersten Seite. Strategie: erst Ghostscript via `proc_open` (`gs`), Fallback auf PHP-Imagick wenn `gs` nicht installiert. 96 DPI, max 400px Breite, JPEG-Qualität 80 → ~30-80KB pro Thumbnail.
- **Setting `generate_pdf_thumbnails`** (Default off): Pro PDF wird beim Indexieren ein Cover generiert und unter `files/_vsearch_covers/<sha1>.jpg` gecached. Cache-Key = `sha1(absolutePath + mtime)` — beim Replace einer PDF ändert sich der mtime → neues Cover.
- **DCA-Checkbox** „PDF-Vorschaubilder" im Backend unter System → Venne Search → Indexierung. Save-Callback zeigt Hinweis auf nötigen Reindex.
- **Migration `Version220\Mig01_AddPdfThumbnails`** — Spalte `generate_pdf_thumbnails CHAR(1) NOT NULL DEFAULT '0'`.
- **Hard-Timeout 20s** für den Ghostscript-Aufruf, atomares Rename (.tmp → final), damit kaputte/abgebrochene Generationen keinen Müll-Cache hinterlassen.

### Added — Index / Sort (wie bisher in v2.2.0-dev)
- **Dokument-Cover in der Trefferliste:** Datei-Treffer werden mit einem echten Vorschaubild gerendert statt nur dem generischen SVG-Icon. Strategie: (a) Bilddateien zeigen sich selbst, (b) für PDF/DOCX/… wird ein gleichnamiges Bild im selben Verzeichnis als Cover genommen (`flyer.pdf` → `flyer.jpg`/`.png`/`.webp`, auch in Großschreibung), (c) sonst Fallback auf das Icon. Das `<img>` bekommt einen echten `alt=`-Attribut (ALT-Text aus `tl_files.meta` → Titel → „Vorschaubild") — barrierefrei und SEO-sauber, kein Hover-Tooltip-Hack mehr.
- **Sortier-Modus „Nach Dokumentenart" (`sort=type_asc`):** Sortiert lexikographisch nach `content_type` — Pages zuerst, dann Dateien gruppiert nach Extension (docx, pdf, xlsx, …). Innerhalb der Gruppe Tie-Break über `weight DESC`, damit Tag-geboostete Items innerhalb der Dateigruppe oben stehen. Im Frontend-Dropdown als vierte Option verfügbar.
- **`SearchDocument.cover_url`** + **`SearchDocument.content_type`** als Index-Felder. `content_type` ist filterable und sortable; `cover_url` ist nur Anzeige-Metadata.
- **`SearchHit.publishedAt`** als echtes Feld — Multi-Locale-Date-Merge sortiert jetzt global statt nur per Round-Robin (alte Logik vertraute auf Pro-Locale-Reihenfolge, was bei stark unterschiedlich befüllten Indexen falsch sortierte).
- **`tl_files.tstamp` als `published_at` für Datei-Treffer:** Vorher fehlte Files das Datum komplett, Date-Sort hat sie immer ans Ende verbannt. Fallback auf `filemtime()` wenn die DB-Spalte 0 ist.

### Fixed — Ticket FFA (Bernien): noSearch-Vererbung + Relevanz-Reihenfolge
- **„Nicht durchsuchen" wird jetzt über die Seiten-Hierarchie vererbt.** Bisher prüfte der Indexer `tl_page.noSearch` nur auf der Seite selbst — Unterseiten eines abgeschalteten Zweigs (FFA: Root „FFA Filmförderungsanstalt (ALT)" mit 106 Unterseiten, u.a. „Richtlinien") landeten trotzdem im Index. Neuer Service `PageSearchabilityResolver` lädt den Seitenbaum einmal pro Request und entscheidet pro Seite: eigenes Flag → `page_no_search_flag`, Vorfahre mit Flag → `page_no_search_inherited`, Root nicht veröffentlicht → `page_root_unpublished` (entspricht Contaos `PublishedFilter`: `!rootIsPublic` → 404 für den ganzen Baum; Zwischenebenen zählen wie in Contao nicht).
- Greift an allen drei Indexier-Pfaden: `ReindexCatalog` (Plan führt solche Seiten nicht mehr als Site-Item → bereits indexierte werden als Orphan erkannt und beim Finalize entfernt), `IndexableItemProcessor` (defensiver Skip mit lesbarem Grund im Indexier-Log) und `LivePageIndexer` (Save-Hook löscht Seite **plus Nachfahren** aus allen aktiven Locale-Indexen; Speichern einer Root mit `noSearch`/unveröffentlicht räumt den ganzen Baum ab).
- **Live-Indexer löscht jetzt aus allen aktiven Locale-Indexen.** Die Einzel-Delete-Pfade (unveröffentlicht, noindex, hidden, Berechtigung) nutzten `tl_page.language ?: 'de'` — `language` steht aber nur auf Root-Pages, d.h. Unterseiten im `en`-Index wurden nie entfernt (FFA: `page-6`/`page-7` unter einer unveröffentlichten Root blieben im en-Index). Neu: `LivePageIndexer::deletePageEverywhere()`.
- **Lupen-Toggle wirkt auf den ganzen Zweig:** Aus → Seite + alle Nachfahren + deren crawled-Twins aus dem Index; An → Seite + alle Nachfahren reindexiert (Nachfahren mit eigenem Flag bleiben draußen). Response liefert `affected`/`descendants`.
- **Lupen-Icon zeigt vererbten Zustand:** Unterseiten eines abgeschalteten Zweigs bekommen die durchgestrichene Lupe (abgeblendet) mit Tooltip „deaktiviert über die übergeordnete Seite „X"" — vorher sah man dort eine aktive Lupe, obwohl der Zweig laut Startpunkt nicht durchsucht werden sollte.
- **Relevanz-Sortierung: bei gleicher Relevanz jetzt das neueste Dokument zuerst.** Ohne expliziten Tie-Breaker ordnet Meilisearch gleich gut passende Treffer nach interner Doc-ID (= Indexier-Reihenfolge, Files kommen `ORDER BY path`) — „Geschäftsbericht" zeigte 2001, 2002, 2006 … oben. `DocumentIndexer::RANKING_RULES` endet jetzt auf `published_at:desc` (nach `exactness`, damit das Datum nie echte Treffer-Qualität überstimmt). PHP-seitige Re-Rankings (Multi-Locale-Merge, Type-Sort-Tie-Break) nutzen denselben Vergleich (`SearchService::compareRelevance`).
- **Relevanz: nahezu gleich relevante Treffer werden nach Aktualität sortiert** (`SearchService::rankByRelevanceWithRecency`, ε = 0.02 auf Meilisearchs Ranking-Score). Live-Befund nach dem Tie-Break: Geschäftsberichte 2001–2007 standen mit 0.997 weiter vor 2016–2024 (0.987) — nur weil der PDF-Text der alten Berichte mit dem Wort „Geschäftsbericht" beginnt (`exactness: matchesStart`). Treffer werden nach Score sortiert und in Gruppen geschnitten (Score ≥ Gruppen-Maximum − ε), innerhalb der Gruppe neuestes zuerst. Echte Relevanzunterschiede (fehlendes Wort, Tippfehler, Titel- vs. Inhaltstreffer) liegen deutlich über ε und bleiben maßgeblich. **Nach dem Update einmal `venne-search:setup` ausführen** (oder irgendein Indexier-Vorgang), damit die neue Ranking-Rule in den bestehenden Index geschrieben wird.

### Fixed — Ticket 3600 (FFA): Such-Tag-Feld vervollständigt nicht mehr ungefragt
- **Enter übernimmt genau den getippten Begriff.** Bisher wählte Enter ohne Auswahl den ersten Vorschlag: „Verwendung" + Enter wies den vorhandenen Tag „Verwendung Referenzmittel für Kurzfilme" zu. Jetzt gilt: per Pfeiltaste/Maus ausgewählter Vorschlag → dieser Tag; sonst exakter Treffer (Label oder Slug) → vorhandener Tag; sonst wird der Begriff als neuer Tag angelegt. Betrifft Seiten (`PageTagFieldListener`) und Dateien (`FileTagFieldListener`).
- **Vorschlagsliste ist wieder sichtbar.** Das Stylesheet setzt `display:none`, das Skript öffnete die Liste mit `style.display = ''` — das entfernt nur den Inline-Wert, die Liste blieb unsichtbar. Redakteure sahen weder Vorschläge noch „+ als neuen Tag anlegen". Jetzt `display:block`; „+ als neuen Tag anlegen" steht als erste Zeile.
- Auswahl wird bei jedem Tastendruck verworfen (kein Treffer aus einer veralteten Liste), und ein bereits vorhandener Chip wird nicht doppelt angezeigt.

### Changed
- `SearchService::SORT_MODES`-Whitelist um `type_asc` erweitert.
- Frontend-Template auf v0.22 — `data-vsearch-version="0.22"`, Sort-Dropdown um „Nach Dokumentenart", Cover-Img-Rendering mit `onerror`-Fallback.
- API-Antwort liefert pro Hit zusätzlich `coverUrl`, `contentType`, `publishedAt`.

### Removed
- `SearchService::mergeStable()` — wurde durch echte global-sortierte `usort()`-Calls im Multi-Locale-Pfad ersetzt (publishedAt + contentType liegen jetzt im DTO).

### Notes
- **Reindex zwingend nach Update** — neue Index-Felder (`cover_url`, `content_type`, `published_at` für Files) sind in alten Documents nicht vorhanden. Ohne Reindex zeigen Datei-Treffer kein Cover und `type_asc`-Sort sortiert nur Pages korrekt.
- Keine DB-Migration nötig — Index-Schema wird durch `DocumentIndexer::ensureIndex()` beim ersten Upsert automatisch aktualisiert.
- **Releases nur noch als Tag auf `main`** (`vX.Y.Z`). Der Entwicklungs-Branch `dev-v2.2.0` entfällt; Installationen mit `"dev-dev-v2.2.0"` in der `composer.json` auf `"^2.2"` umstellen.

## [2.1.0] — Search Quality

### Added
- **Tag-Boost / Hierarchisierung:** Pro Tag konfigurierbarer Relevanz-Boost (1.0 / 1.5 / 2.0 / 3.0 / 5.0 / 10.0). Treffer mit höher gewichteten Tags landen in der Ergebnisliste oben, auch wenn der Suchbegriff nur über den Tag matcht. Beispiel: Eine Seite „Einreich- und Sitzungstermine" mit Boost-Tag „Fristen" (5.0) erscheint bei der Suche „Fristen" über allen Volltext-Treffern. Boost-Wert wandert pro Indexierung in `SearchDocument.weight`; Sort-Reihenfolge: `weight DESC, indexed_at DESC`.
- **Datei-Metadaten-Auflösung:** Such-Treffer für Dateien zeigen jetzt den im Contao-Dateibaum hinterlegten Titel statt des humanisierten Dateinamens, plus den ALT-Text als Hover-Tooltip. Locale-aware aus `tl_files.meta` (zuerst exakter Match, dann `enabled_locales`-Reihenfolge, sonst erster verfügbarer Eintrag). Fallback auf bisheriges Verhalten wenn keine Meta-Daten gepflegt sind.
- **Sortier-Dropdown:** Endnutzer können in der Frontend-Suche zwischen „Relevanz", „Neueste zuerst" und „Älteste zuerst" wählen.
- **Dateityp-Filter-Pills:** Pre-defined Buttons für PDF / Excel / Word / Text / OpenDoc / RTF, kombinierbar mit Tag-Filtern. Pills sind nur sichtbar wenn der Type-Filter „Dateien" oder „Alle" ist.
- **URL-State / History-API:** Suchanfragen sind jetzt bookmark- und teilbar. Browser-Back/Forward stellt den vorherigen Such-Zustand (Query, Filter, Sort) wieder her — User verliert seine Suche nicht mehr beim Klick auf ein Ergebnis und Zurück. Pro Modul eindeutiger Hash-Prefix (`#vs<modul-id>:…`), mehrere Such-Module auf einer Seite koexistieren konfliktfrei.
- **Setting `index_hidden_pages`:** Steuert ob Seiten mit gesetztem `tl_page.hide`-Flag („Im Menü nicht anzeigen") in den Such-Index aufgenommen werden. Default `true` (= bisheriges Verhalten der Versionen vor v2.1).
- **Modul-Setting `vsearch_open_in_new_tab`:** Optional alle Suchergebnisse in neuem Tab öffnen. Standardmäßig deaktiviert — der URL-State-Mechanismus ist die saubere Lösung für Browser-Back-Verhalten.
- **`SearchDocument.alt_text`** als zusätzliches searchable Attribut (Reihenfolge: title > tags > alt_text > content).

### Changed
- `SearchService::search()` akzeptiert neuen Parameter `string $sort` (Whitelist: `relevance`, `date_desc`, `date_asc`).
- `FrontendSearchController` akzeptiert die neuen Query-Params `?sort=…` und `?ext[]=…`.
- `TagRepository`-Methoden geben zusätzlich das `boost`-Feld zurück (rückwärtskompatibel — fehlende Spalte fällt auf 1.0).
- Tag-Chips in der Trefferliste markieren Boost-Tags (>1.0) mit Pin-Icon und Outline.

### Migrations
- `Version210\Mig01_AddTagBoost` — Spalte `boost DECIMAL(4,2) NOT NULL DEFAULT 1.00` in `tl_venne_search_tag`.
- `Version210\Mig02_AddIndexHiddenPages` — Spalte `index_hidden_pages CHAR(1) NOT NULL DEFAULT '1'` in `tl_venne_search_settings`.

### Notes
- Re-Index aller Indexe nach Update empfohlen — neue Tag-Boosts und Datei-Metadaten erfordern frische Documents im Index. Tag-Boost-Änderungen lösen einen automatischen Reindex der zugewiesenen Items aus (DCA `save_callback`).
- Schaltet ein Admin das Setting „Versteckte Seiten indexieren" um, weist das Backend auf einen erforderlichen Reindex hin.

## [2.0.0] — Mehrsprachigkeit, Tag-System, Search-Analytics

### Added
- **Mehrsprachigkeit:** File-Locale-Detection mit fünf Strategien (Override → Page-Embedding → Pfad-Hint → Filename-Hint → Default). Pro Frontend-Modul/-Element konfigurierbares Locale; mehrere Locales gleichzeitig durchsuchbar via `multi-search`.
- **Tag-System:** Eigenständige Tabellen `tl_venne_search_tag` + `tl_venne_search_tag_assignment` mit Backend-Tree-Picker, Drag-and-Drop-Massentagging, Inline-Combobox, Farbe + Beschreibung pro Tag. Tags landen mit dem Index und sind frontendseitig als Filter-Chips klickbar.
- **Search-Analytics:** Anonyme Aggregation aller Suchanfragen pro API-Key via Plattform-Endpoint `POST /api/v1/analytics/search-events`. **Direkter Send pro Such-Request** (fire-and-forget, 2 s Timeout) — kein Cron, kein Buffer, kein User-Setup nötig. Plattform-Dashboard mit Top-Queries, Zero-Result-Filter, Sparkline und CSV-Export.
- **File-Locale-Override-UI:** Pro Datei direkt aus dem Documents-Panel die Sprache übersteuern.
- **Backend:** Neuer Status-Block "Analytics" mit Live-Buffer-Stand und manuellem Flush-Button.

### Changed
- `tl_page.keywords` (CSV) wird beim Update einmalig in Tags überführt; das Feld bleibt im DCA, ist aber als Legacy markiert.
- `SearchService::search()` akzeptiert optional eine Locale-Liste (`array $locales`) für Multi-Index-Queries.
- `IndexableItemProcessor` schreibt Tags aus dem neuen Tag-System statt aus `keywords`.

### Migrations
- `Version200\Mig01_AddMultilingualSupport` — Spalten `default_file_locale`, `file_locale_overrides`, `analytics_enabled` in `tl_venne_search_settings`; `vsearch_locale` in `tl_module` + `tl_content`.
- `Version200\Mig02_AddTagSystem` — Tabellen anlegen + Legacy-Keywords einmalig migrieren.

## [1.0.2] — 2026-04-30
### Added
- Backend-Setting "Such-Strenge" (strict / balanced / tolerant).

## [1.0.1] — 2026-04-30
### Fixed
- URL-Generierung respektiert pro Site den richtigen Suffix.

## [1.0.0] — 2026-04-29
- Initial Release.
