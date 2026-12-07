..  include:: /Includes.rst.txt

.. _architecture:

============
Architecture
============

The extension hooks into the TYPO3 v14 Records module using PSR-14
events and an XClass. It does not modify the core module but augments
it with alternative visualizations.

The controller delegates table visibility and header actions to Core through
:php:`AlternativeDatabaseRecordList`. It uses Core query builders for search,
then applies workspace overlays before preparing data for Fluid. There is no
parallel query cache or separate legacy search implementation.

.. _architecture-services:

Services
========

.. list-table::
    :header-rows: 1
    :widths: 30 70

    *   -   Service
        -   Responsibility

    *   -   :php:`ViewModeResolver`
        -   Determines active view mode based on request params >
            user prefs > TSconfig. The built-in modes come from
            :php:`ViewTypeRegistry::BUILTIN_TYPES`.

    *   -   :php:`GridConfigurationService`
        -   Parses TSconfig for per-table field mappings, caches results

    *   -   :php:`RecordGridDataProvider`
        -   Enriches Core record-list rows with thumbnails, icons and workspace state

    *   -   :php:`RecordFilterConfigurationService`
        -   Resolves TSconfig, TCA, database column metadata, field permissions,
            workspace- and mount-scoped category options, and configuration
            warnings (cached per request)

    *   -   :php:`RecordFilterStateService`
        -   Reads filter visibility and validates submitted filter values
            against configured filters and offered options

    *   -   :php:`RecordFilterQueryService`
        -   Applies validated active filters to TYPO3 record-list query
            builders using overlay-aware SQL and translation sub-selects

    *   -   :php:`RecordFilterViewDataFactory`
        -   Builds Fluid-ready filter panel data, configuration warnings, and
            active-filter metadata for browser download forwarding

    *   -   :php:`WorkspaceOverlaySqlUtility`
        -   Stateless SQL builder for workspace-overlaid predicates, outer
            translation matching, ``shownUid`` / ``liveUid`` expressions, and
            overlay-aware ``ORDER BY`` expressions

    *   -   :php:`TcaTableConfigurationService`
        -   The single place that turns a TCA field into a localized column
            label, and the only one that knows how TYPO3 labels system
            columns such as ``crdate``, ``tstamp``, ``pid`` or ``sortby``

    *   -   :php:`ListSortingViewFactory`
        -   Builds the sorting-mode toggle, the field-sorting dropdown, the
            sortable column headers and the bulk-edit header

    *   -   :php:`ThumbnailService`
        -   Generates backend thumbnails using TYPO3's ProcessedFile API

    *   -   :php:`ViewTypeRegistry`
        -   Manages built-in and custom view types from TSconfig/events

    *   -   :php:`ArrayUtility`
        -   Normalizes TYPO3 TSconfig, request, and TCA arrays at typed
            boundaries for PHPStan max

    *   -   :php:`DatabasePaginator`
        -   Paginator for pre-fetched database records, extending
            :php:`TYPO3\CMS\Core\Pagination\AbstractPaginator`

.. _architecture-listeners:

Event listeners
===============

.. list-table::
    :header-rows: 1
    :widths: 30 30 40

    *   -   Listener
        -   Event
        -   Purpose

    *   -   :php:`GridViewButtonBarListener`
        -   ``ModifyButtonBarEvent``
        -   Injects the view-mode dropdown into the DocHeader

    *   -   :php:`RecordFilterButtonBarListener`
        -   ``ModifyButtonBarEvent``
        -   Adds the :guilabel:`Show filters` menu entry

    *   -   :php:`RecordFilterAdditionalContentListener`
        -   ``RenderAdditionalContentToRecordListEvent``
        -   Renders the filter panel (and active-filter download state) above
            the classic List View

    *   -   :php:`RecordFilterQueryListener`
        -   ``ModifyDatabaseQueryForRecordListingEvent``
        -   Applies validated filters via SQL to record-list and download
            queries and forwards active filter URL parameters to Core's list
            for Records module requests

.. _architecture-resolution:

View mode resolution
====================

The view mode is determined with strict precedence:

1.  Request parameter ``?displayMode=grid`` (highest priority, also
    saves the preference)
2.  User preference stored in ``$BE_USER->uc['records_view_mode']``
3.  Page TSconfig ``mod.web_list.viewMode.default``
4.  Fallback: ``list``

.. _architecture-ajax:

Preference persistence
======================

The view dropdown links to the Records module with ``displayMode`` and
the current filter, search, and sorting parameters. The controller stores
the selected mode in the backend user configuration when handling that
request. :php:`ViewModeController` also exposes AJAX endpoints for custom
integrations that need to read or change the preference.

.. _architecture-css:

CSS architecture
=================

The extension uses a **base + view-specific** CSS pattern.
``base.css`` is loaded automatically for all view modes (including
custom types) and contains shared components:

-   **Recordlist heading** -- table header bar with title and action
    buttons
-   **Pagination** -- Core list view navigation (record range, page
    input, first/prev/next/last buttons)
-   **Sorting mode toggle** -- segmented control for manual vs.
    field-based sorting
-   **Sorting dropdown** -- field sorting dropdown and disabled state

View-specific files only contain styles unique to that view:

-   ``grid-view.css`` -- card layout, drag-drop, field type formatting,
    workspace state indicators
-   ``compact-view.css`` -- table structure, sticky columns, zebra
    striping, scroll shadows
-   ``teaser-view.css`` -- teaser cards, status badges, meta information

``base.css`` is prepended by :php:`ViewTypeRegistry::getCssFiles()`.
Custom view types receive it automatically -- they only need to provide
their own view-specific CSS.

.. _architecture-bootstrap:

Bootstrap 5 integration
========================

The views use TYPO3 v14 backend components. Grid cards use CSS Grid with
automatically fitted columns and a minimum width of 320 pixels (360 pixels
on wide screens). Small screens use a single column. The legacy
``gridView.cols`` setting does not control this layout.

All CSS uses TYPO3's CSS custom properties (``--bs-body-bg``,
``--bs-body-color``, ``--bs-border-color``) for automatic dark mode
compatibility.

.. _architecture-native-actions:

Native TYPO3 14 action controls
================================

The alternative record list views deliberately reuse TYPO3 14's native
backend action components instead of inventing a parallel edit-dialog
system.

Visible record edit affordances (title links, edit icons, translation
edit links) use TYPO3's native contextual record edit web component:

-   ``typo3-backend-contextual-record-edit-trigger``

That component receives two URLs:

-   ``edit-url`` -- the full FormEngine route (``record_edit``)
-   ``url`` -- the contextual edit route (``record_edit_contextual``)

This matches TYPO3 core behavior:

-   if the user preference for contextual editing is enabled, TYPO3 opens
    the edit form in the native sheet-style contextual editor
-   if the preference is disabled, TYPO3 falls back to the regular content
    frame edit view

The controller precomputes both URLs in PHP for each record and grouped
translation and exposes them as:

-   ``record.editUrl``
-   ``record.contextualEditUrl``
-   ``translation.editUrl``
-   ``translation.contextualEditUrl``

This avoids fragile inline Fluid route construction for nested
``edit[table][uid]=edit`` parameters.

Additional modal-style actions use TYPO3-native backend controls as well:

-   ``typo3-backend-dispatch-modal-button`` for iframe-based modal tools
    such as move/reposition dialogs
-   standard TYPO3 dispatch actions for info/history/window-manager
    interactions

Visibility toggles
------------------

Inline hide/show buttons do not submit handcrafted DataHandler
``data[table][uid][hidden]`` payloads. They call TYPO3's core
``record_toggle_visibility`` AJAX endpoint through
``@typo3/core/ajax/ajax-request.js``.

Before the POST request is sent, the shared action component adds TYPO3's
``sudoModeInterceptor`` from
``@typo3/backend/security/sudo-mode-interceptor.js``. This keeps the
alternative views aligned with Core record-list behavior for protected
tables or fields. Sensitive records such as backend users and backend user
groups can therefore trigger TYPO3's password/sudo confirmation before the
visibility toggle is executed.

The request body contains only the Core endpoint's expected values:

-   ``table`` -- the table name
-   ``uid`` -- the record UID
-   ``action`` -- either ``hide`` or ``show``

On success the component updates the record's visibility button, styling,
and badge in place. For ``pages`` records it also dispatches the page-tree
refresh event so the backend navigation reflects the changed state.

Copy, cut, and delete delegate to Core's :js:`ContextMenuActions`. Record
action dropdowns use the native HTML Popover API and TYPO3 dropdown styles,
so menus can open above scrolling containers without custom positioning
JavaScript.

.. _architecture-labels:

Labels
======

All catalogs are XLIFF 2.0 under :file:`Resources/Private/Language/`, with
:file:`locallang.xlf` as the English source and locale-prefixed target files
for German, French, Spanish and Italian. References use the TYPO3 v14 domain
syntax (``records_list_types.messages:<key>``), never ``LLL:EXT:``.

Two rules decide where a label comes from:

Core owns its data model
    Column labels for system fields use core references
    (``core.general:LGL.creationDate``, ``core.core:labels.sorting``, …), so a
    column header reads the same here as in the Core list view and the record
    info panel. Those strings follow the installed core language packs; install
    the language pack for a backend language to see them translated.

This extension owns its own chrome
    Everything the extension renders itself -- the view switcher, sorting
    controls, filter panel, pagination, empty states, drag-and-drop
    announcements, workspace badges -- comes from this extension's catalog, so
    it is translated in all five languages regardless of which core language
    packs are installed.

:php:`TcaTableConfigurationService::translateTcaLabel()` is the only place that
resolves a label reference. It exists because
:php:`LanguageService::sL()` returns its input unchanged when a reference
cannot be resolved: a missing key would otherwise be printed verbatim instead
of falling back. :file:`Tests/Unit/Language/LabelCatalogTest.php` fails the
build when a referenced core label does not exist, when a target file drops a
placeholder, when two keys carry the same English text, or when a German label
outgrows the control it sits in.
