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
