..  include:: /Includes.rst.txt

.. _configuration:

=============
Configuration
=============

All configuration is done via Page TSconfig under
:typoscript:`mod.web_list`.

..  important::

    Global Page TSconfig of packages (:file:`Configuration/page.tsconfig`) is
    merged in package order: for the same key, the package loaded last wins.
    This extension's own file sets ``viewMode.default``,
    ``viewMode.allowed``, ``gridView.cols`` and per-table settings. When your
    site package sets these options in its own
    :file:`Configuration/page.tsconfig`, let it require
    ``webconsulting/records-list-types`` in its :file:`composer.json`, so it
    loads after this extension; otherwise its values are overwritten and a
    custom view type is missing from the View menu. Page TSconfig stored in a
    page record always wins. After changing a TSconfig file, flush the caches.

.. _configuration-view-mode:

View mode settings
==================

.. _configuration-view-mode-default:

..  confval:: mod.web_list.viewMode.default
    :name: conf-viewmode-default
    :type: string
    :default: ``list``

    The default view mode when no user preference exists.

    Available options: ``list``, ``grid``, ``compact``, ``teaser``,
    or any custom type registered via TSconfig or PSR-14 event.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        mod.web_list.viewMode.default = grid

.. _configuration-view-mode-allowed:

..  confval:: mod.web_list.viewMode.allowed
    :name: conf-viewmode-allowed
    :type: string (comma-separated)
    :default: ``list,grid,compact,teaser``

    Comma-separated list of allowed view modes. Setting only one value
    hides the view mode toggle entirely. A custom view type appears in the
    View menu only when it is listed here; append it to the default list
    with :typoscript:`allowed := addToList(timeline)`.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        # Only allow list and grid
        mod.web_list.viewMode.allowed = list,grid

        # Force list view only (hides toggle)
        mod.web_list.viewMode.allowed = list

    ..  deprecated:: 1.1.0

        The pre-1.0 key :typoscript:`mod.web_list.allowedViews` is still
        read when :typoscript:`mod.web_list.viewMode.allowed` is not set,
        but logs a deprecation once per request. It remains a compatibility
        alias in version 2.0; use :typoscript:`viewMode.allowed` in new
        configuration.

.. _configuration-view-mode-table:

..  confval:: mod.web_list.viewMode.table.<table>
    :name: conf-viewmode-table
    :type: string
    :default: *(empty)*

    Default view mode for a specific table in single-table mode. This is
    used when no explicit ``displayMode`` parameter and no table-specific
    user preference exists. The configured mode must also be allowed by
    :typoscript:`mod.web_list.viewMode.allowed`.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        mod.web_list.viewMode.table {
            pages = grid
            tx_news_domain_model_news = teaser
            tt_content = compact
        }

.. _configuration-pagination:

Pagination
==========

Pagination matches TYPO3 Core List View behavior:

-   **Multi-table mode** (default page view): Shows a limited number
    of records per table (default 20). If a table has more records, an
    "Expand table" button links to single-table mode. No pagination
    controls are shown.
-   **Single-table mode** (after clicking a table name or "Expand
    table"): Full pagination at top and bottom with record range
    indicator, page input field, first/prev/next/last buttons, and
    reload button.

.. _configuration-pagination-limit-per-table:

..  confval:: mod.web_list.viewMode.itemsLimitPerTable
    :name: conf-viewmode-limitpertable
    :type: int
    :default: ``20``

    Maximum records shown per table in multi-table mode. Falls back
    to ``mod.web_list.itemsLimitPerTable`` (TYPO3 Core setting) if
    not set.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        mod.web_list.viewMode.itemsLimitPerTable = 30

.. _configuration-pagination-type-limit-per-table:

..  confval:: mod.web_list.viewMode.types.<type>.itemsLimitPerTable
    :name: conf-viewmode-type-limitpertable
    :type: int
    :default: *(inherits ``viewMode.itemsLimitPerTable``)*

    Override the multi-table per-table limit for a specific view type before
    falling back to :typoscript:`mod.web_list.viewMode.itemsLimitPerTable`,
    TYPO3 Core's :typoscript:`mod.web_list.itemsLimitPerTable`, and ``20``.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        mod.web_list.viewMode.types.canvas.itemsLimitPerTable = 15

.. _configuration-pagination-items-per-page:

..  confval:: mod.web_list.viewMode.itemsPerPage
    :name: conf-viewmode-itemsperpage
    :type: int
    :default: ``100``

    Global default for the number of records displayed per page in all
    alternative view modes. Set to ``0`` to disable pagination entirely
    (show all records).

    ..  code-block:: typoscript
        :caption: Page TSconfig

        # Show 50 records per page in all view modes
        mod.web_list.viewMode.itemsPerPage = 50

        # Disable pagination (show all records)
        mod.web_list.viewMode.itemsPerPage = 0

.. _configuration-pagination-per-type:

..  confval:: mod.web_list.viewMode.types.<type>.itemsPerPage
    :name: conf-viewmode-type-itemsperpage
    :type: int
    :default: ``100`` (``300`` for compact)

    Override the items-per-page setting for a specific view type. The
    built-in defaults are:

    -  **grid**: ``100``
    -  **compact**: ``300`` (compact rows are denser, so more records fit)
    -  **teaser**: ``100``
    -  Custom types: ``100``

    ..  code-block:: typoscript
        :caption: Page TSconfig

        # Show 200 records per page in grid view
        mod.web_list.viewMode.types.grid.itemsPerPage = 200

        # Show 500 records per page in compact view
        mod.web_list.viewMode.types.compact.itemsPerPage = 500

        # Disable pagination for teaser view
        mod.web_list.viewMode.types.teaser.itemsPerPage = 0

        # Custom view type with 50 records per page
        mod.web_list.viewMode.types.myview.itemsPerPage = 50

.. _configuration-grid-cols:

..  confval:: mod.web_list.gridView.cols
    :name: conf-grid-cols
    :type: int
    :default: ``4``

    Legacy integration setting read by ``GridConfigurationService::getColumnCount()``
    for custom templates. Valid range: 2--6. The built-in Grid View uses responsive
    CSS and does not read this setting; adjust a custom view's CSS to change its
    column layout.

    ..  code-block:: typoscript
        :caption: Page TSconfig

        mod.web_list.gridView.cols = 3

.. _configuration-table:

Per-table configuration
=======================

Configure how each table appears in Grid and Teaser views:

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.gridView.table.tx_news_domain_model_news {
        titleField = title
        descriptionField = teaser
        imageField = fal_media
        preview = 1
    }

.. _configuration-table-titlefield:

..  confval:: mod.web_list.gridView.table.<table>.titleField
    :name: conf-table-titlefield
    :type: string
    :default: TCA ``ctrl.label`` field

    Field to use as the card title. Falls back to the TCA label field
    if not configured, or ``uid`` if no TCA label exists.

.. _configuration-table-descriptionfield:

..  confval:: mod.web_list.gridView.table.<table>.descriptionField
    :name: conf-table-descriptionfield
    :type: string
    :default: *(empty)*

    Field to display in the card body (at most three lines, above the field
    rows) and in the ``teaser`` column of the Teaser view and of custom views
    that list ``teaser`` in :typoscript:`displayColumns`. Leave empty to hide
    the description area; the Teaser view then picks the first of ``teaser``,
    ``abstract``, ``description``, ``bodytext`` and ``short`` the table has.

.. _configuration-table-imagefield:

..  confval:: mod.web_list.gridView.table.<table>.imageField
    :name: conf-table-imagefield
    :type: string
    :default: *(empty)*

    FAL field for the card thumbnail. Must be a field of type ``file``
    with FAL configuration (``sys_file_reference``).

.. _configuration-table-preview:

..  confval:: mod.web_list.gridView.table.<table>.preview
    :name: conf-table-preview
    :type: boolean
    :default: ``1``

    Enable or disable thumbnail previews for this table. Set to ``0``
    to always show a placeholder icon instead of the image.

.. _configuration-filter-chapter:

Record filters and Canvas view
==============================

Record filters and the opt-in Canvas view have dedicated configuration
chapters:

..  toctree::
    :maxdepth: 1
    :titlesonly:

    Filters
    Canvas

.. _configuration-examples:

Common configurations
=====================

News records
------------

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.gridView.table.tx_news_domain_model_news {
        titleField = title
        descriptionField = teaser
        imageField = fal_media
        preview = 1
    }

Frontend users
--------------

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.gridView.table.fe_users {
        titleField = name
        descriptionField = email
        imageField = image
        preview = 1
    }

Content elements
----------------

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.gridView.table.tt_content {
        titleField = header
        descriptionField = bodytext
        imageField = image
        preview = 1
    }

.. _configuration-user-tsconfig:

User TSconfig
=============

Control view mode behavior per user or user group.

.. _configuration-force-view:

Force a specific view
---------------------

Disable the toggle and force a specific view for a user group:

..  code-block:: typoscript
    :caption: User TSconfig

    options.layout.records {
        forceView = grid
    }

Disable alternative views for a user group
------------------------------------------

..  code-block:: typoscript
    :caption: User TSconfig

    mod.web_list.viewMode.allowed = list

.. _configuration-advanced:

Advanced configuration
======================

Disable grid view for specific pages
-------------------------------------

..  code-block:: typoscript
    :caption: Page TSconfig

    [page["uid"] == 123 || page["pid"] == 123]
        mod.web_list.viewMode.allowed = list
    [end]

.. _configuration-resolution:

View mode resolution precedence
================================

The active view mode is determined in this order:

1.  **Request parameter** (:typoscript:`?displayMode=grid`) --
    highest priority
2.  **User preference** (stored in backend user settings)
3.  **Page TSconfig** (:typoscript:`mod.web_list.viewMode.default`)
4.  **Fallback**: ``list``

This means:

-   URL parameters always win (useful for sharing links)
-   User preferences are remembered across sessions
-   TSconfig defines the default for new users
