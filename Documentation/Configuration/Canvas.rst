..  include:: /Includes.rst.txt

.. _configuration-canvas:

===================
Canvas view (Beta)
===================

The Canvas view displays all tables of a page as zones and their records as
cards on one surface. It is currently **Beta** and **opt-in**: by default it is
registered as a built-in view type but excluded from
:typoscript:`mod.web_list.viewMode.allowed`.

.. _configuration-canvas-enable:

Enabling the Canvas view
========================

Add ``canvas`` to :typoscript:`mod.web_list.viewMode.allowed` in Page TSconfig:

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.viewMode.allowed := addToList(canvas)

.. _configuration-canvas-reference:

TSconfig reference
==================

..  confval:: mod.web_list.canvasView.relations
    :name: conf-canvasview-relations
    :type: string
    :default: ``selected``

    Controls how relations between cards are displayed on the canvas. Allowed
    values are ``off``, ``selected``, and ``all``. Any unrecognized value falls
    back to ``selected``.

..  confval:: mod.web_list.canvasView.persistLayout
    :name: conf-canvasview-persistlayout
    :type: boolean
    :default: ``1``

    Controls whether editors may arrange cards and zones and persist their
    layout. Set to ``0`` to hide the Arrange mode.

..  confval:: mod.web_list.viewMode.types.canvas.itemsLimitPerTable
    :name: conf-canvas-itemslimitpertable
    :type: int
    :default: *(inherits ``viewMode.itemsLimitPerTable``, then core ``itemsLimitPerTable``, then ``20``)*

    Maximum number of cards per table zone in the all-tables canvas. Tables
    with more records show a link to the single-table canvas unless
    :typoscript:`mod.web_list.disableSingleTableView` is enabled.

..  confval:: mod.web_list.viewMode.types.canvas.itemsPerPage
    :name: conf-canvas-itemsperpage
    :type: int
    :default: ``100``

    Number of cards per page in single-table canvas mode.

..  confval:: mod.web_list.viewMode.types.canvas.displayColumns
    :name: conf-canvas-displaycolumns
    :type: string (comma-separated)
    :default: ``label,datetime,teaser``

    Display columns resolved for canvas cards (with ``columnsFromTCA = 0`` by
    default).

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list {
        viewMode {
            allowed := addToList(canvas)
            types.canvas {
                itemsLimitPerTable = 20
                itemsPerPage = 100
                displayColumns = label,datetime,teaser
            }
        }
        canvasView {
            relations = selected
            persistLayout = 1
        }
    }

.. _configuration-canvas-relations:

Relations
=========

The Canvas view draws lines between related cards and adds a text list of
related records to each card.

What is drawn
-------------

-   Relations whose two ends are both cards on the current canvas. The arrow
    points from the record that has the relation field to the record it uses.
-   Categories: the line runs from the record to its category, as editors see
    it in the form, although TYPO3 stores this relation on the category.
-   ``select`` and ``group`` fields that point to records, MM relations, and
    parent relations inside one table (such as ``sys_category.parent``).
-   A translation shown inside a card counts for that card.

What is not drawn
-----------------

-   Relations whose other end is on another page or not loaded (for example
    beyond ``itemsLimitPerTable`` or on another pagination page).
-   Translation and origin pointers (``l10n_parent``, ``l10n_source``,
    ``t3_origuid``).
-   Soft references (such as links inside rich text) and ``_STRING`` rows.
-   Relations through exclude fields the current backend user may not read.

Modes
-----

:typoscript:`mod.web_list.canvasView.relations` sets the initial mode:

-   ``selected`` *(default)*: draws the lines of the selected, hovered, or
    focused card.
-   ``all``: draws every line between visible cards.
-   ``off``: skips all relation queries and draws no lines.

Reference index
---------------

Lines follow TYPO3's reference index (:sql:`sys_refindex`), which TYPO3 keeps
current when records are saved in the backend. If lines are missing or wrong,
for example after a direct database import, update the index:

..  code-block:: bash

    vendor/bin/typo3 referenceindex:update

A relation is only drawn when its field still exists in the TCA of the table.

Workspaces
----------

In a workspace the canvas shows the relations of the workspace: a category
added or removed there is connected or not connected on the canvas, and LIVE
stays as it is. One limit is described in
:ref:`known-problems-canvas-relations-workspace-local-mm`.

.. _configuration-canvas-arrangements:

Arrangements
============

Saved card positions are stored per backend user, per page, and per scope
(``*`` for the all-tables canvas, or the table name for a single-table canvas).
Each user has their own arrangement.

Set :typoscript:`mod.web_list.canvasView.persistLayout = 0` to turn off
arrangement persistence on a page. Arrange mode is then hidden, and the module
runs no queries against the layout table.

Arrangements live in the database table ``tx_recordslisttypes_canvas_layout``.
Each row stores up to 2,000 card positions; when that limit is exceeded, the
oldest untouched entries are dropped first.

After installing or updating to this version, update the database schema to
create ``tx_recordslisttypes_canvas_layout``: :guilabel:`Maintenance > Analyze
Database Structure`, or ``vendor/bin/typo3 extension:setup``. Until the table
exists the canvas works without Arrange mode, and administrators see a
notice.

Rows belonging to deleted backend users or deleted pages are not removed
automatically. To clear saved arrangements, truncate the table or delete rows
directly in the database:

..  code-block:: sql
    :caption: Clear saved canvas arrangements

    -- Remove all saved arrangements
    TRUNCATE TABLE tx_recordslisttypes_canvas_layout;

    -- Remove arrangements of one backend user
    DELETE FROM tx_recordslisttypes_canvas_layout WHERE be_user = 42;
