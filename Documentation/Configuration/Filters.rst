..  include:: /Includes.rst.txt

.. _configuration-filters:

==============
Record filters
==============

Record filters add an optional filter panel to the TYPO3 Records module.
Editors enable the panel through :guilabel:`View > Show filters` after a
specific table has been selected. The panel is intentionally table-scoped:
multi-table page overviews keep their compact overview, while single-table
views can expose fields that fit the selected record type. Its visibility is
stored in the user's Records module settings, like search and clipboard.

Filters are configured with Page TSconfig and use TCA and the database schema
as metadata for labels, field aliases, column types, and availability. Submitted
values are validated and applied directly in SQL via TYPO3's record-list query
event in every view — including the classic List View — so LIVE and workspaces
share one database-level evaluation path.

A record matches a filter when either its default-language row (or free-mode
translation) or one of its connected translations in the selected languages the
editor may access satisfies the active filters (matching the rule TYPO3 Core
uses for its search box). This translation branch is skipped for ``pages``,
respects ``mod.web_list.hideTranslations``, and runs only when at least one
non-default language is selected.

Every active filter preserves its state across pagination, sorting, search,
edit return URLs, view switches, docheader toggles, and the docheader language
selector. When a filter is active and an editor triggers TYPO3's record
download action, :file:`RecordFilters.js` appends the active filter values to
Core's download settings form on submission so the exported file contains only
matching records.

If filters or search return no records, the selected table section and filter
panel remain visible with an empty-result notice. If a table has no usable
filters (and no configuration warnings), no filter panel is rendered.

.. _configuration-filters-minimal:

Minimal setup
=============

The extension ships useful defaults, so most installations do not need
table-specific TSconfig:

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.filters {
        enabled = 1
        autoDefaults = title,dateRange,hidden,categories
    }

The default IDs are resolved against each selected table. Filters whose backing
TCA fields do not exist are skipped automatically. This keeps the setup useful
for new tables added later without requiring a matching TSconfig block.

.. _configuration-filters-table:

Table-specific filters
======================

Use :typoscript:`mod.web_list.filters.table.<table>` only when a table needs
different filters, better labels, or field-specific search configuration.

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.filters.table.tx_news_domain_model_news {
        fields = title,dateRange,categories,topNews,hidden

        title {
            type = text
            fields = title,teaser
        }

        dateRange {
            field = datetime
        }

        topNews {
            type = boolean
            field = istopnews
            label = Top News
            falseLabel = No
            trueLabel = Yes
        }
    }

.. _configuration-filters-reference:

TSconfig reference
==================

..  confval:: mod.web_list.filters.enabled
    :name: conf-filters-enabled
    :type: boolean
    :default: ``1``

    Enables or disables the filter feature for the current Page TSconfig
    scope. When set to ``0``, filtering is disabled regardless of
    :typoscript:`provider`.

..  confval:: mod.web_list.filters.provider
    :name: conf-filters-provider
    :type: string
    :default: ``native``

    Selects the active filter provider for a page: ``native``,
    ``recordlist_filter``, or ``auto``. Unknown values fall back to
    ``native``.

..  confval:: mod.web_list.filters.recordlistFilter.hideAddonNote
    :name: conf-filters-recordlistfilter-hideaddonnote
    :type: boolean
    :default: ``0``

    When set to ``1``, hides the add-on note inside the
    ``georgringer/recordlist-filter`` editor for administrators.

..  confval:: mod.web_list.filters.recordlistFilter.workspaceNotice
    :name: conf-filters-recordlistfilter-workspacenotice
    :type: boolean
    :default: ``1``

    When set to ``1``, shows a warning notice in workspaces while the
    installed ``georgringer/recordlist-filter`` package is not
    workspace-aware.

..  confval:: mod.web_list.filters.autoDefaults
    :name: conf-filters-autodefaults
    :type: string (comma-separated)
    :default: ``title,dateRange,hidden,categories``

    Filter IDs used when a table has no explicit
    :typoscript:`mod.web_list.filters.table.<table>.fields` setting.

..  confval:: mod.web_list.filters.table.<table>.enabled
    :name: conf-filters-table-enabled
    :type: boolean
    :default: ``1``

    Enables or disables filters for a single table.

..  confval:: mod.web_list.filters.table.<table>.fields
    :name: conf-filters-table-fields
    :type: string (comma-separated)
    :default: inherited from :typoscript:`autoDefaults`

    Controls which filters are displayed for a table. Use ``none`` to hide all
    filters for one table.

..  confval:: mod.web_list.filters.table.<table>.<filter>.enabled
    :name: conf-filters-filter-enabled
    :type: boolean
    :default: ``1``

    Enables or disables a single filter.

..  confval:: mod.web_list.filters.table.<table>.<filter>.type
    :name: conf-filters-filter-type
    :type: string
    :default: derived from the filter ID

    Supported types are ``text``, ``boolean``, ``dateRange``, ``select``,
    and ``category``.

..  confval:: mod.web_list.filters.table.<table>.<filter>.field
    :name: conf-filters-filter-field
    :type: string
    :default: derived from the filter ID

    Database/TCA field used by ``boolean``, ``dateRange``, ``select``, and
    ``category`` filters. Field aliases are resolved before use.

..  confval:: mod.web_list.filters.table.<table>.<filter>.fields
    :name: conf-filters-filter-fields
    :type: string (comma-separated)
    :default: derived from the filter ID

    Fields searched by ``text`` filters. Non-existing fields are skipped.

.. _configuration-filters-aliases:

Built-in aliases
================

..  list-table::
    :header-rows: 1
    :widths: 20 30 50

    *   -   Alias
        -   Type
        -   Behavior

    *   -   ``title`` or ``label``
        -   ``text``
        -   Searches the TCA ``ctrl.label`` field, or the configured
            ``fields`` list.

    *   -   ``hidden``
        -   ``boolean``
        -   Uses TCA ``ctrl.enablecolumns.disabled`` and shows
            :guilabel:`Any`, :guilabel:`Visible`, and :guilabel:`Hidden`.

    *   -   ``date`` or ``dateRange``
        -   ``dateRange``
        -   Uses common date fields such as ``datetime``, ``date``,
            ``starttime``, or TCA ``ctrl.crdate``.

    *   -   ``category`` or ``categories``
        -   ``category``
        -   Uses the first TYPO3 many-to-many category field found on the
            table.

.. _configuration-filters-category:

Category filter
===============

The category filter is generic for TYPO3 tables that use a many-to-many
category field with ``sys_category_record_mm``. It ignores ``sys_category``
itself and skips tables without a compatible category field.

Category options are grouped by default-language category and loaded once per
request without a hard row limit. Available translations are appended in
brackets, and long translated labels are shortened visually while keeping the
full label in the option title. For non-admin editors, options are restricted
to categories on readable pages and within the editor's category mounts
(including sub-categories). Inside a workspace, options reflect the workspace
overlay (showing draft titles while keeping the live UID as option value, and
excluding delete placeholders and other workspaces).

Submitted category values are validated against the options offered to the
current user; unknown or disallowed category UIDs are ignored.

.. _configuration-filters-permissions-validation:

Permissions, validation, and warnings
=====================================

*   **Schema and access checks:** A filter is offered and applied only when its
    backing field exists as a real database column and the current user may
    read it (``tables_select`` and ``non_exclude_fields`` for exclude fields).
    Text filters drop unreadable fields and are omitted if none remain.
*   **Input validation:** Submitted values are checked against each filter's
    definition (``0``/``1`` for booleans, static options for selects, valid ISO
    calendar dates for date ranges, permitted option UIDs for categories).
    Invalid values are ignored instead of raising database errors or narrowing
    the list. Parameter binding follows the database column type, date ranges
    on native ``datetime`` columns cover the full end day, and undated records
    (``0`` or ``NULL``) never match a date range.
*   **Configuration warnings:** When a configured filter is dropped for a
    configuration reason — an unsupported ``type``, a ``select`` field without
    static TCA ``items``, or a field without a database column — a warning
    callout is shown in the filter panel. Filters dropped because of missing
    user permissions never emit warnings.

.. _configuration-filters-workspaces:

Workspace behavior
==================

In an active workspace, record filters are wrapped in an overlay-aware SQL
predicate across all view modes, including the classic List View:

*   every supported filter type (``text``, ``boolean``, ``dateRange``,
    ``select``, and ``category``) evaluates the workspace version's values and
    category relations when a version exists, and the live row otherwise;
*   conditions on ``uid`` compare the UID displayed by the list rather than a
    version's physical UID;
*   moved-away live rows and versions from other workspaces never match;
*   in the alternative views, the module search box (:html:`searchTerm`),
    counts, and sorting (explicit and default) are evaluated with the same
    workspace-overlay SQL semantics, while the classic List View keeps TYPO3
    Core's native search.

.. _configuration-filters-providers:

Filter providers
================

The extension requires ``georgringer/recordlist-filter`` and provides a Page
TSconfig switch to choose which filter implementation is active on a page.
Exactly one filter UI and one set of filter conditions run per page.

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.filters {
        # native | recordlist_filter | auto
        provider = native

        recordlistFilter {
            hideAddonNote = 0
            workspaceNotice = 1
        }
    }

Provider values
---------------

*   ``native`` (default): uses this extension's own filter panel and query
    conditions. Nothing of ``recordlist_filter`` is active. Updating an
    installation changes nothing until you opt in.
*   ``recordlist_filter``: activates ``georgringer/recordlist-filter`` in all
    views (List, Grid, Compact, Teaser and Canvas). This extension's filter panel,
    :guilabel:`View > Show filters` entry, and ``recordFilters`` query
    parameters are disabled. If ``recordlist_filter`` is not loaded, the
    provider falls back to ``native``.
*   ``auto``: uses ``recordlist_filter`` when the extension is loaded and
    ``native`` otherwise.

Setting :typoscript:`mod.web_list.filters.enabled = 0` disables filtering for
both providers.

Comparison
----------

*   **Native filters** offer a fixed set of TSconfig-defined filters per table
    (``text``, ``boolean``, ``dateRange``, ``select``, ``category``). The
    state lives in the URL, and the filters work in workspaces.
*   **recordlist_filter** lets editors build rule trees on any readable field
    with ``AND``/``OR`` groups, negation, and relation or count operators.
    Rules are saved per backend user and table, with an optional overview flag
    for multi-table lists.

Notices and options
-------------------

*   **All-tables notice:** In the all-tables Grid, Compact, Teaser and Canvas
    views, ``recordlist_filter`` cannot attach its buttons, because they need
    the table markup of the List view.
    Instead, an info notice above the list names every readable table on the
    page that has a saved overview filter — including tables whose filter
    matches nothing — and links to the single-table view where the editor is
    available.
*   **Workspace notice:** In ``georgringer/recordlist-filter`` 0.1.0, filters
    are not workspace-aware. Changed records are filtered by their live values,
    and relation option lists can include workspace rows. When a saved filter
    applies inside a workspace, a warning notice informs the editor. Set
    :typoscript:`mod.web_list.filters.recordlistFilter.workspaceNotice = 0` to
    suppress this notice. Use ``native`` where workspace-accurate filtering is
    needed.
*   **Add-on note:** ``recordlist_filter`` shows administrators a note about
    its commercial presets add-on. Set
    :typoscript:`mod.web_list.filters.recordlistFilter.hideAddonNote = 1` to
    hide it. The default (``0``) keeps the note visible.

Routes, permissions, and admin module
-------------------------------------

*   **Closed routes by default:** Requests to the two routes of
    ``recordlist_filter`` (its filter sheet and its save route) are answered
    with HTTP 403 unless ``recordlist_filter`` is the provider for the
    requested page, the backend user may use the Records module and may read
    that page (page ``0`` is for administrators only).
*   **Per-group rollout:** ``recordlist_filter``'s relation option lists show
    record titles across the whole target table without checking page
    permissions. Where editors must not see each other's records, keep
    :typoscript:`provider = native` in Page TSconfig and enable
    ``recordlist_filter`` per trusted user group in User TSconfig:

    ..  code-block:: typoscript
        :caption: User TSconfig

        page.mod.web_list.filters.provider = recordlist_filter

*   **Hidden admin module:** This extension ships :file:`Configuration/user.tsconfig`
    to hide ``recordlist_filter``'s :guilabel:`Query records` module from the
    backend menu by default. Bring it back in User TSconfig when needed:

    ..  code-block:: typoscript
        :caption: User TSconfig

        options.hideModules := removeFromList(system_database_recordlist_query)
