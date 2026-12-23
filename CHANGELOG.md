# Changelog

All notable changes to this project are documented in this file.

## 2.1.4 — 2026-12-23

### Changed

- Match Records List Examples 2.1.4, which refreshes the shared stylesheet imports. The view API and runtime behaviour are unchanged.

## 2.1.3 — 2026-12-23

### Changed

- Keep the package version in sync with Records List Examples 2.1.3. The view API and runtime behaviour are unchanged.

## 2.1.2 — 2026-12-20

Makes the configured description field visible, keeps page-scoped view types
apart, and ships the complete licence text.

### Fixed

- **`descriptionField` has an effect.** `mod.web_list.gridView.table.<table>.descriptionField`
  was read but never shown. Grid cards now show the description above the field
  rows, three lines at most and not a second time as a field row. The `teaser`
  column of the Teaser view and of custom views uses the configured field before
  the usual teaser field names. Both show only fields the backend user may read.
- **View modes are cached per page.** `ViewModeResolver` kept the first page's
  view modes for the whole request, so a view type registered in the Page
  TSconfig of another page could be missing from the View menu.

### Changed

- **Licence.** `LICENSE` is the complete, unmodified GNU GPL version 2; before, it
  stopped after the first paragraph of the preamble. The README and the manual
  name webconsulting GmbH as copyright holder.
- **Documentation.** The manual and the README explain the Page TSconfig load order
  for site packages (require this extension, append custom types with
  `addToList()`), and the install steps name the GitHub repository, because the
  package is not on Packagist.
- **Tests.** The functional suite is condensed from 659 to 97 tests.

## 2.1.1 — 2026-12-08

Simplifies the Canvas toolbar, closes the post-2.1.0 code follow-ups, and brings
cross-browser (Firefox, Safari/WebKit), touch input and accessibility fixes.

### Changed

- **Simpler Canvas toolbar.** Collapsed the multi-row toolbar to a single row:
  state filters and relation mode use compact `<select>` controls, the duplicate
  table-pill row and List-view toolbar button are gone, the jump-to-match button
  appears only while filtering with matches, and the selection bar floats over
  the top of the canvas stage.
- **Canvas view graduates out of Beta.** Removed the Beta badge, unused
  `canvas.beta`, `canvas.beta.title` and `canvas.tables` XLIFF units across all
  five language catalogs, and remaining Beta wording in the manual. The Canvas
  view remains opt-in via `mod.web_list.viewMode.allowed`.

### Fixed

- **Hardened `rawRecord` allow-list.** `RecordFieldPermissionService::filterRawRecordForView()`
  now keeps only known TCA columns and declared structural/ctrl columns,
  preventing unmapped database columns from reaching custom templates.
- **Per-user Canvas browser storage.** Canvas view state, session restoration
  and the unconfirmed arrangement journal are now keyed by backend `userId` in
  addition to page and scope.
- **Editor root search with `recordlist_filter`.** Saved filters now apply on
  page `0` root searches through `PageAccessResolver::resolveListPageId()`.
- **Pagination and DocHeader List-view URLs.** Single-table Canvas links to the
  core List view now translate the page number against
  `mod.web_list.itemsLimitSingleTable`, and switching to List view via the
  DocHeader dropdown strips alternative-view array parameters (`pointer[...]`,
  `sort`, `sortingMode`).
- **Admin editability checks in `ListSortingViewFactory`.** Schema existence,
  `AccessReadOnly`, and non-versioned workspace live-editing rules are now
  enforced for administrators as well as editors.
- **Instant Canvas workspace feedback on hide/unhide.** Toggling visibility of a
  versioned record in a workspace now adds the `Changed` workspace badge and
  updates the zone summary, selection bar and state filter counts immediately.
- **Canvas save clamping and keepalive size budget.** Coordinates are clamped to
  `±100000` consistently across parsing, committing, journaling and saving, and
  `savePayloads()` splits chunks at a 48 KiB UTF-8 byte ceiling so unload
  `keepalive` requests stay safely under browsers' 64 KiB cap.
- **Orphaned languages in custom views.** Connected translations and page
  translations in orphaned languages are now listed and marked with the warning
  indicator across Grid, Compact, Teaser and Canvas views, guarding empty flag
  identifiers.
- **Firefox, Safari/WebKit, touch and screen-reader fixes.** Detached hidden
  state `<option>` elements instead of relying on `<option hidden>` (Safari),
  handled `Escape` and keyboard shortcuts when Safari drops button focus to
  `document.body`, prevented Safari trackpad viewport pinch and added two-finger
  touch pinch zoom, refined touch Arrange drag thresholds, added a fixed
  positioning fallback for `[popover]` action menus when CSS Anchor Positioning
  is absent, scoped `aria-describedby` on the Arrange button to zoom `< 75%`,
  and exposed the floating selection bar as a labeled region.

## 2.1.0 — 2026-12-08

A new view for the Records module, and a choice between two filter
implementations. Both are off until you switch them on. The release contains
the security fixes of 2.0.6.

### Added

- **Canvas view (Beta, opt-in).** All tables of a page on one zoomable surface:
  a zone per table, a card per record, lines between related records. It is made
  for pages that hold several related tables, such as news with their
  categories. Switch it on with
  `mod.web_list.viewMode.allowed := addToList(canvas)`.
  - Relations come from TYPO3's reference index: a record and its categories,
    a user and their groups, a record and its parent. Only relations between
    cards on the canvas are drawn, and only through fields the user may read.
    Three modes: for the selected card, all, off.
  - Select a card to get its record actions (edit, hide, delete, info, history,
    copy, cut) in the selection bar.
  - The quick filter and the state chips (visible, hidden, scheduled, expired,
    changed in the workspace) dim what does not match; nothing moves.
  - Arrange mode: move cards and whole tables by mouse or keyboard. The
    arrangement is saved per user, page and table scope. Records added later
    are placed next to the arranged ones; saved cards never move on their own.
  - It works in workspaces and with translations, as the other views do.
  - Below 768 px, and if the canvas script cannot run, the same markup is a
    card grid with all actions.
- **Filter providers.** `mod.web_list.filters.provider` chooses between this
  extension's filters (`native`, the default) and Georg Ringer's
  `recordlist_filter` (`recordlist_filter`, or `auto`). It is Page TSconfig, so
  it can differ per site and page tree, and per user group through User
  TSconfig. See "Filter providers" in the manual.
- `ModifyRecordViewVariablesEvent`: listeners can add variables to the template
  of any view type.
- `mod.web_list.viewMode.types.<type>.itemsLimitPerTable`: the number of
  records per table in the all-tables list, per view type.

### Changed

- **New required package: `georgringer/recordlist-filter` ^0.1.** Nothing of it
  is active or visible until you select its provider: its filters do not run,
  its two routes answer HTTP 403, and its admin module "Query records" is
  hidden from the module menu (User TSconfig `options.hideModules`; the manual
  says how to bring it back).
- **New database table** `tx_recordslisttypes_canvas_layout` for saved
  arrangements. Update the database schema after the upgrade (Maintenance →
  Analyze Database Structure, or `vendor/bin/typo3 extension:setup`). Until
  then the canvas works without Arrange mode.
- The filter panel, its menu entry and the view switcher are no longer shown
  for a page the user cannot access. A page version that belongs to another
  workspace counts as such a page.
- A page deleted in the current workspace opens in the List view.

### Known limits of the Beta

- The canvas was checked in Chrome only. Firefox, Safari, touch input and
  screen readers are untested.
- With the provider `recordlist_filter`, an editor's saved filter is not
  applied to a search from the root page, where its editor is not shown either.
- An arrangement moved shortly before leaving the page is kept in the browser
  tab and sent on the next visit; it is not tied to the logged-in user.

## 2.0.6 — 2026-12-07

A security release for the Grid, Compact and Teaser views. It matters for
every installation with backend users who are not administrators. Found by
independent code reviews.

### Security

- Cards show a field only when the backend user may read it. The Teaser view
  took the first text field of a table for its teaser line (for pages the
  abstract), and all three views used the title, description and image fields
  from Page TSconfig, without checking the user's field permissions. An editor
  without access to such a field could read its value on the card. The record
  title now falls back to the title TYPO3 shows everywhere else.
- Password fields are never shown. A password field used as a display column
  showed the stored hash.
- Sorting by a field the user may not read is refused, and such fields are no
  longer offered in the sorting menu.
- The alternative views list the page TYPO3 checked access for. A request
  with a malformed page id (`id=10abc`) passed TYPO3's check for page 10, but
  the views read the parameter themselves, got 0 and listed the records of the
  root level for the tables the user may read.
- The record data handed to custom view templates (`rawRecord`, also through
  the paginator) no longer contains exclude fields the user has no access to
  and, for non-admins, fields of type `passthrough`. For every user it no
  longer contains password fields, FlexForm fields, the stored diff data of
  translations and the settings of user records. A custom template that prints
  one of these fields gets nothing for it. Database columns without a TCA
  entry are passed on as before.
- A thumbnail is no longer taken from a hidden file reference.

### Fixed

- The hide, delete and history actions follow TYPO3's own rules: access to the
  table's "hidden" field, `options.showHistory`, `options.disableDelete`,
  read-only tables, tables without versioning in a workspace, and the user's
  own account.
- Search over several page levels: a record found on a sub page shows its
  translations again. They were looked up on the start page only, so a
  translated record appeared as untranslated.

## 2.0.5 — 2026-12-07

### Fixed

- Downloads export the filtered records. Version 2.0.4 announced this, but in
  the browser the active filter was never attached to the download, so the file
  still contained the whole table. Core's download form has a field named
  `id`, which hid the form's own id from the script that adds the filter. Found
  by trying the download in a real backend; a JavaScript test now covers it.

### Changed

- The JavaScript tests run in CI (`Build/Scripts/runTests.sh -s js`, Node.js,
  no dependencies to install).

## 2.0.4 — 2026-12-07

A release for the record filters. They had no functional tests; an audit with
419 new ones confirmed 21 defects, which this release fixes. Two of them let a
backend user learn things they may not see.

### Security

- Filters respect field permissions. A filter on a field the backend user may
  not read (an exclude field without permission) is neither offered nor applied,
  and the text filter no longer searches such fields. Before, a restricted
  editor could probe the values of hidden fields.
- The category filter only offers categories the user may see: the editor's
  category mounts with their sub-categories and page read access are respected,
  and versions of other workspaces no longer appear. Before, draft titles of
  categories were offered to everyone, also in the live workspace. A submitted
  category that is not among the offered ones is ignored.

### Fixed

- Classic List View: paging, column sorting and returning from an edit form
  keep the active filter. Before, page 2 of a filtered list was page 2 of the
  unfiltered list.
- The docheader toggles ("Show search", "Show clipboard") and the language
  selector keep the filter and the view in every view.
- Downloads export the filtered records. Before, the button announced the
  filtered number and the file contained the whole table.
- Workspaces: filters, sorting and counts work on the record as the workspace
  shows it, in every view including the classic List View. The category filter
  uses the categories of the workspace version, and the search box of the
  Grid, Compact and Teaser views searches all searchable fields again (it had
  been reduced to label and uid since TYPO3 14 removed `ctrl.searchFields`).
  A filtered workspace page no longer runs thousands of queries.
- Translations: a record is found when one of its connected translations in
  the selected languages matches, as the core search does.
- Date ranges on native `DATETIME` columns include the whole end day, and a
  range with only an end date no longer lists every record without a date.
- Select filters keep "01" and "1" apart on string columns; values that do not
  belong to a filter are ignored instead of being cast or causing a database
  error.
- Text filters find values that contain `%` or `_` on SQLite.
- A filter on a TCA field without a database column is not offered, and the
  filter panel reports filters that were dropped for a configuration reason
  (unknown type, select without static items, no database column).
- No empty filter box for a table without filters; a pointer beyond the last
  page shows the last page; the `pages` list counts the rows it shows.
- TSconfig for a built-in view type, for example
  `mod.web_list.viewMode.types.grid.itemsPerPage = 100`, no longer removes that
  view's stylesheet, icon and label.
- The Grid, Compact and Teaser templates rendered the multi-record-selection
  attribute with a literal `\"true\"`; two PHPStan errors in the controller.

### Changed

- "Hidden" and every other filter type also list a record whose connected
  translation matches, not only records whose default-language row matches.
- Non-admin users need the field permission for a category field (TYPO3 marks
  category fields as exclude fields, for example `tt_content:categories`) to
  get the category filter.
- On SQLite, text filters fold ASCII letters only (a limit of SQLite's
  `LOWER()` and `LIKE`); the result is now the same in the live workspace and
  in workspaces on every database.

## 2.0.3 — 2026-11-20

### Fixed

- TYPO3 14.3.11 added a twelfth constructor argument (`PageLanguageInformationService`) to
  `TYPO3\CMS\Backend\Controller\RecordListController`. The subclass still passed eleven, so the
  Records module failed with an `ArgumentCountError` for every view. The argument is accepted and
  passed through, and `typo3/cms-*` now requires `^14.3.11` (14.3.12 has the same controller).
  Older 14.3 releases cannot construct the class any more.

### Changed

- The grid, compact and teaser views follow the core list in 14.3.11: records stored on the
  listed page in a language that cannot be selected there (the page has no translation into it,
  or the site does not configure it) are listed, marked with a warning icon, and the module shows
  the core warning message above them.
- The replicated module initialisation uses `LanguageMarker::DEFAULT_LANGUAGE` like core.

## 2.0.2 — 2026-10-24

### Changed

- Refresh compatible Composer development tools and dependency audit coverage.
- Use the explicit dependency-resolution XML option supported by PHPUnit 12 and 13, removing the deprecated execution-order syntax.
- Use a distinct default-record reference when enriching translations, satisfying the current strict PHPStan overwrite check.
- Resolve development dependencies against the actual PHP runtime instead of a synthetic PHP 8.4.0 platform; retain the PHPUnit 12 fallback.
- Pin current CI action releases and patched MariaDB images; require PHP 8.4 and 8.5 checks.

## 2.0.0 - 2026-09-24

- Restore the 1.2.0 Records module interface after the 1.3.0 UI overhaul.
  Grid cards again show their field labels and values in the compact card body;
  List, Grid, Compact and Teaser remain selectable in the View dropdown.
- Restore the earlier filter panel spacing. The 1.3.0 panel used
  `--typo3-recordlist-padding-*` outside `.recordlist`, where TYPO3 does not
  define those variables, so its padding disappeared.
- Release in lockstep with Records List Examples 2.0.0. The companion package
  requires this exact version so future releases cannot silently drift.

## 1.2.0 - 2026-09-19

Translation and UI pass over every view in English and German, one canonical TCA
label resolver, and a smaller controller.

### Added

- `record.pageLabel`, `noRecords.resetAll`, `table.expand`, `table.collapse`,
  `action.editColumns` and a description for each built-in view mode
  (`viewMode.*.description`) — in English, German, French, Spanish and Italian.
- Empty state with an action: when filters or a search term produced the empty
  list, a "Reset filters and search" button clears both and returns to the
  unfiltered view.
- The table heading link that switches between one table and all tables now
  carries an accessible name ("List only this table" / "List all tables").
- The view switcher entries show their description as a tooltip. The option was
  documented but never rendered.
- `LabelCatalogTest` guards: referenced core labels must exist in the core
  catalogs, translations must keep every placeholder of their source, plural and
  select expressions must declare an `other` branch, German labels in compact
  controls must stay within a length budget, and no two keys may carry the same
  English text.

### Fixed

- Column labels for system fields reached the UI raw: `core.general:LGL.sorting`
  does not exist in TYPO3, and `LanguageService::sL()` echoes an unresolved
  reference back instead of returning an empty string, so grid cards and the
  sorting dropdown showed the key itself. `crdate`, `tstamp` and `pid` showed
  their bare field name for the same reason — TYPO3 v14 adds those columns to
  every schema with the field name as label.
- Records without a usable title rendered the English literal `[No title]`
  instead of core's localized "No title" placeholder.
- The compact view rendered its full column header row above an empty table.

### Changed

- One canonical TCA label resolver: `TcaTableConfigurationService::getFieldLabel()`
  is now the single place that turns a field into a column label. The near-copies
  in `RecordGridDataProvider` and `RecordFilterConfigurationService` are gone, and
  an unresolved reference no longer reaches the screen.
- Core owns the wording of its own data model, so system columns use
  `core.general:LGL.*` and `core.core:labels.sorting`. Everything this extension
  renders itself keeps its own catalog, which ships all five languages regardless
  of which core language packs are installed.
- One term per concept: the sortable column headers and the sorting dropdown both
  use `sort.ascending`/`sort.descending`, the identifier column and the card
  footer both say "ID", the sorting button group uses `sortingMode.label`, and the
  two "edit the shown columns" buttons share `action.editColumns`.
- `ViewModeResolver` no longer keeps its own copy of the built-in view modes; it
  derives them from `ViewTypeRegistry::BUILTIN_TYPES`.
- The sorting-mode toggle, the field-sorting dropdown, the sortable column headers
  and the bulk-edit header moved out of the controller into
  `Service\ListSortingViewFactory` (RecordListController 2039 → 1595 lines).

### Removed

- `sorting`, `filter.option.visible` and `filter.option.hidden` — duplicates of
  `sortingMode.label`, `state.visible` and `state.hidden`.
- `drag.dropped` and `translation.translated`, which nothing referenced.
- `Tests/Unit/ConstantsTest.php`, which compared constants with their own literals.

## 1.1.1 - 2026-09-12

### Fixed

- TYPO3 14.3.7 added an eleventh constructor argument (`RecordIdentityRenderer`) to
  `TYPO3\CMS\Backend\Controller\RecordListController`. The subclass still passed ten, so the
  Records module failed with an `ArgumentCountError` at dependency-injection time — for every
  view, not only the ones this extension adds. The argument is accepted and passed through, and
  `typo3/cms-*` now requires `^14.3.7`, which is also the security release for
  TYPO3-CORE-SA-2026-022.

## 1.1.0 - 2026-09-12

Label and translation quality pass, small accessibility fixes, removal of dead
configuration and a stricter quality baseline.

### Added

- French, Spanish and Italian label files as machine drafts (segment state `translated`). TYPO3 only uses them while `$GLOBALS['TYPO3_CONF_VARS']['LANG']['requireApprovedLocalizations']` is disabled; set the state to `final` after review.
- Labels for texts that were hard-coded in English: JavaScript notifications and live-region announcements (`notification.*`, `a11y.*`), the delete confirmation, date range field names (`filter.range.from/to`), the reorderable list name (`a11y.reorderableList`), pagination landmarks and indicators (`pagination.regionTop/Bottom`, `pagination.records`, `pagination.pageOfTotal`), the Yes/No/Hidden badges, the card footer (`record.idLabel`, `record.onPage`), `translation.free.title`, `translation.edit` and `action.editColumn`.
- `action.unhide` and `action.cancel`, `action.delete.confirm` and `action.delete.confirmButton`.
- Unit tests that guard the catalog: every referenced key exists, every unit carries a translator note, target files mirror the source ids, only ICU placeholders are used, templates and JavaScript contain no hard-coded English, JavaScript fallbacks match the source text and every JavaScript prefix is exported to `TYPO3.lang`.
- `Build/Scripts/runTests.sh -s lint` (PHP syntax check and XLIFF well-formedness).

### Changed

- One term per concept in English and German: *View* (`button.viewMode`, was "List Type"), *List view / Grid view / Compact view / Teaser view* (DE *Listenansicht / Rasteransicht / Kompaktansicht / Teaseransicht*), *Sorting mode* with *Manual* (was "Drag & Drop") and *By column*, *Hide record / Unhide record* (Core wording, replaces "Show record (currently hidden)"), *Free mode* (was "FREE"), *Translate to {language}*, *Page {page} of {total}* and *Records {from}–{to} of {total}*, *Element history / Page history*, *Filters / Show filters / Apply / Reset*, sentence case throughout.
- The label catalog is XLIFF 2.0 with 2-space indentation, a `<note>` per unit and ICU MessageFormat placeholders only; `%d`/`%s` placeholders are gone. Every PHP, Fluid and TSconfig reference uses the TYPO3 14 translation domain `records_list_types.messages:key`; Core labels use `core.core`, `core.common` and `core.mod_web_list`.
- Visibility toggles are state aware in every view and carry matching `aria-label`s; translation rows use the same action labels as records; the sorting mode toggle exposes `aria-pressed`; icon-only actions in the generic view have accessible names.
- Untitled records show the Core label *No title* instead of "N/A" or "Untitled".
- `GridViewActions.js`: `lang()` substitutes `{name}` placeholders; the controller exports the `drag.`, `action.`, `notification.`, `a11y.`, `pagination.` and `state.` prefixes and Core `labels.no_title` for JavaScript.
- `image.previewOnly` reads "Preview only. The frontend may not show this image for this record type."
- Quality baseline: PHPStan level 8 with strict rules and PHPat, PHP-CS-Fixer with the TYPO3 coding standards (`typo3/coding-standards`), CI with lint and Composer audit, CGL dry run, PHPStan, unit tests on PHP 8.3 and 8.4 (8.5 as allowed failure) and functional tests against MariaDB 10.11. The auto-commit job is gone; `composer.lock`, `public/index.php` and `Documentation/README.md` are no longer tracked.
- README restructured (What it is, Requirements, Install, Configure, Use, Develop, Docs, License).
- Require TYPO3 14.3.6+ within v14.
- Reuse Core table visibility, table ordering, header buttons and bulk actions through a small `AlternativeDatabaseRecordList` adapter; remove reflection and duplicate record-list initialization.
- Delegate copy, cut, delete and move requests to Core JavaScript APIs; remove the nonexistent clipboard AJAX endpoint and duplicate modal/request code.
- Replace stale maintenance reports and duplicated README content with the current RST manual and a reproducible local development guide.

### Deprecated

- Page TSconfig `mod.web_list.allowedViews`: use `mod.web_list.viewMode.allowed`. The legacy key still works, logs one `E_USER_DEPRECATED` per request and will be removed in 2.0.
- Label ids `action.show`, `action.show.detail` and `action.hide.detail`: use `action.unhide` and `action.hide`. The aliases stay in the catalog (`subState="deprecated"`) until 2.0.

### Fixed

- `RecordActions.html` referenced the missing key `action.unhide`; the key exists now and the partial has accessible names on every action.
- `GenericView.html` had untranslated `title="Edit"` and `title="Delete"`; `TeaserCard.html` rendered "Untitled" and "Hidden" in English only.
- `GridViewActions.js` announced "hidden"/"visible" and showed "Move failed", "Update failed", "Unknown error" and "Request failed" in English regardless of the backend language.
- Alternative views enforce the Core page-access guard and table visibility rules, including explicitly requested tables, wildcard hiding and per-table overrides.
- Preserve scalar Page TSconfig options for Core table actions, including download and column-selector visibility.
- Fix keyboard reordering: stop duplicate grab/drop handling and initialize the drag context before calculating compatible positions.
- Preference tests authenticate a real backend user instead of skipping persistence checks.

### Removed

- `Configuration/TsConfig/Page/mod.tsconfig` (194 lines that TYPO3 never loaded) and the duplicate `allowedViews` line in `Configuration/page.tsconfig`.
- Label ids `pagination.of` (sentence fragment) and `historyOverlay.pageFrameTitle` (duplicate of `historyOverlay.pageTab`).
- Unused `GridViewQueryListener` and `GridViewRecordActionsListener` caches and the `RecordActionsViewHelper` that only read the unpopulated cache. Custom templates should use the documented record payload and `RecordActionDropdown` partial; Core query events remain supported.
- Unused `RecordGridDataProvider::getRecordsForTable()` and `getRecordCount()` query paths, including the obsolete `ctrl.searchFields` parser. Record queries run through Core `DatabaseRecordList`; row enrichment remains available through `buildRecordDataFromRow()`.
- Heuristic middleware warnings and their diagnostic service. They did not establish whether rendering failed; normal Core error handling and the view selector remain available.
- Coverage exclusions for nonexistent model files and removed helpers.

## 1.0.7 - 2026-07-25

### Fixed

- Record icons in the compact and grid views were hard-sized with `width`/`height` (12px and 14px), overriding TYPO3's `--icon-size` contract. Because `.icon`'s `line-height` still came from the core `icon-size-small` value, the artwork was squeezed inside a taller line box. Content-block icons are authored on a 16-unit viewBox, so 12px rendered them at 0.75× with sub-pixel strokes. Both views now size icons through `--icon-size` and render at the native 16px; row height is unchanged.
- Compact-view tree connectors were pinned at `left: 15px`, but `.compactview-row__icon` is a centred flex child of the 34px icon column, putting the icon's center at 17px. The connectors were 2px off the icon they were meant to meet. They now derive from a `--cv-tree-x` token.

### Changed

- Every icon size in `compact-view.css`, `grid-view.css` and `base.css` is now expressed as `--icon-size` instead of `width`/`height`, so `.icon`'s box and line box can no longer drift apart. Chrome glyphs (sort indicator, badges, toggles, row actions, sorting dropdown) keep their existing 12/14px sizes — only the mechanism changed.

## 1.0.6 - 2026-07-06

### Changed

- Refreshed the TYPO3 v14 extension icon and updated audited dependencies.

## 1.0.5 - 2026-06-11

### Fixed

- The Records module crashed with an `ArgumentCountError` because the XCLASS'd `RecordListController` gained a wider DI constructor while the compiled container still built the core service with the core constructor arguments. The core controller service is now replaced by a container alias. **v1.0.4 is broken — upgrade straight to this release.**

## 1.0.4 - 2026-06-11

### Fixed

- Custom view `templateRootPath`/`partialRootPath`/`layoutRootPath` from TSconfig now take precedence over the built-in paths. Previously a custom view's partial sharing a name with a built-in one (e.g. `TranslationStrip`, `RecordActions`) silently resolved to the built-in file.
- Hidden rows in the compact view used a surface darker than the page in dark mode; the visibility state bar used the TYPO3 warning *text* color, which renders near-white in dark mode.

### Changed

- Hidden records share one visual language across Grid, Compact, and Teaser: amber-tinted background plus a 3px amber state bar, with text kept at full opacity for WCAG 2.2 AA contrast.
- Untranslated translation slots render as recessed muted rows with solid hairlines instead of dashed borders; teaser translation rows form one attached panel per parent card.
- Low-contrast subtle-gray text (placeholders, badges, UIDs) bumped to muted gray; opacity fades on hidden/deleted rows replaced with muted colors; workspace markers use inset shadows so rows stay aligned.

## 1.0.3 - 2026-06-05

### Added

- Column selector ("Spalten anzeigen") and collapse control for the page translations sub-list in alternative view modes (Grid, Compact, Teaser, custom).

### Changed

- Reduced grid view ID pill contrast to meet WCAG 2.2 AA minimum.
- Split record view enrichment out of `RecordListController` for maintainability.

## 1.0.0 - 2026-05-24

First stable release for TYPO3 v14.3 LTS.

### Added

- Alternative Records module view modes: Grid, Compact, Teaser, and custom TSconfig-driven views.
- Workspace-aware record overlays, filters, sorting, pagination, language indicators, and record actions.
- PHP 8.3, 8.4, and 8.5 CI coverage for unit and functional tests.
- PHPUnit 12 lock with a PHPUnit-latest compatibility lane for PHPUnit 13.
- Clover and HTML coverage reports on the PHP 8.5 CI jobs.

### Changed

- Updated development tooling to PHPStan 2.1.55, PHP-CS-Fixer 3.95.2, PHPUnit 12.5.26, and TYPO3 14.3.1.
- Pinned PHPStan analysis to the PHP 8.3 lower bound while testing newer PHP runtimes in CI.

### Security

- Backend fragment HTML is sanitized with the dedicated `records-list-types-backend-fragments` sanitizer preset.
- PHPUnit now fails on notices, PHPUnit notices, deprecations, risky tests, and warnings.
