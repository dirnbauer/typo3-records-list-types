..  include:: /Includes.rst.txt

.. _usage:

=====
Usage
=====

After installation, open :guilabel:`Content > Records` in the TYPO3
backend. The extension adds a view-mode dropdown to the module header
when at least two view modes are allowed for the current page.

.. _usage-switch-view:

Switch view mode
================

Use the view-mode dropdown in the DocHeader to switch between the
standard List View and the alternative Grid, Compact, Teaser, or custom
views. The selected mode is stored in the backend user configuration and
used again on later visits.

The Canvas view appears in the same dropdown when it is allowed for the
page. See :ref:`usage-canvas`.

.. _usage-filter-records:

Filter records
==============

Select a table and enable :guilabel:`View > Show filters` to display the
configured filter panel. The filters work in every view, including the
classic List view. In a workspace they work on the record as the workspace
shows it: a changed title, visibility, date or category is found before it
is published.

.. _usage-canvas:

Canvas view (Beta)
==================

The Canvas view shows all tables of a page on one surface. Each table is a
zone. Each record is a card. Lines show which records on the page use each
other.

The view is in Beta. Details may still change. It is offered only where an
integrator has allowed it, see :ref:`configuration-canvas-enable`.

.. _usage-canvas-when:

When to use it
--------------

Use the canvas to look at a page as a whole:

-   Which tables the page holds and how many records each has.
-   Which records are hidden, scheduled, expired or changed in the
    workspace.
-   Which records use a category, a group or another record of the page,
    and which are not used at all.

The List view is the better choice for work on many records: sorting,
comparing columns, selecting several records, editing them together and
downloads. The canvas shows a limited number of cards per table. It has no
multi-record selection and no sorting controls. Positions on the canvas
never change the sorting of records.

.. _usage-canvas-open:

Open the canvas
---------------

Choose :guilabel:`Canvas view` in the view-mode dropdown. The choice is
remembered like the other view modes.

The title of a zone opens the canvas of that table alone. This single-table
canvas has the pagination and the record filters of the other views. Its
zone title leads back to all tables.

The canvas remembers zoom, position, collapsed tables and the relations
setting for each page. This is stored in the browser. Zoom and position come
back as long as the canvas shows largely the same records. When it shows
other records, for example another page of a table or the result of a
filter, it opens as on a first visit.

.. _usage-canvas-zones:

Zones and cards
---------------

A zone has a header with the table title and the number of records. When
the canvas shows only part of a table, the number reads "20 / 150": 20 cards
of 150 records. Coloured dots with numbers count the hidden, scheduled and
expired records and those changed in the workspace.

The buttons of a zone header:

-   :guilabel:`New record` creates a record of this table.
-   :guilabel:`Filters` opens the table alone with its filter panel.
-   The arrow collapses the zone to its header and shows it again.

A header shows what fits beside the title. Zoom in to see all of it.

The chips above the surface collapse and show the tables as well. They stay
in reach when a zone is scrolled out of view.

When a table has more records than the canvas shows, its last card reads
"+130 more records". It opens the single-table canvas.

A card shows the icon and title of the record, its ID, the language and its
state: hidden, scheduled, expired, the workspace state, free translation.
Below that it shows up to two fields, a thumbnail when the table has a
preview image, and the number of relations on this canvas. When another
language than the default is selected in the language menu, the card also
lists its translations.

.. _usage-canvas-selection:

Select a card and use its actions
---------------------------------

Click a card to select it. The selection bar appears at the end of the row
with the table chips. It shows the title and state of the card and its
actions:

-   hide or show the record,
-   edit it,
-   delete it (after a confirmation),
-   a menu with Info, History, Copy and Cut.

Table chips that the bar would cover are hidden while a card is selected;
in the single-table canvas the same goes for the pagination.

Click the title of a card, or double-click the card, to edit the record. It
opens in the editor that slides in from the side. When you close it after
saving, the canvas reloads and the card is still selected.

For the selected card, the translations on the card can be used: click a
translation to edit it, or a missing language to translate the record.

Click the background, press :kbd:`Escape` or use the close button of the
bar to deselect.

.. _usage-canvas-relations:

Relations
---------

A line connects two cards when one record references the other, for example
a content element and its categories, or a category and its parent. The
arrow points to the record that is used.

The :guilabel:`Relations` control sets what is drawn:

-   :guilabel:`Selected` draws the lines of the selected card. The cards it
    is not related to step back. Lines also show for the card under the
    pointer.
-   :guilabel:`All` draws every line.
-   :guilabel:`Off` draws none.

A card with relations shows their number, for example "3 relations here".
Click the number to select the card and bring it and its related cards
into view.

Only relations between cards on the canvas are drawn. Records on other
pages, and records beyond the number of cards shown, are not part of it.
Screen readers read the related records of a card as text.

The control is missing when relations are switched off for the page. What
exactly is drawn, and what to do when lines are missing, is described in
:ref:`configuration-canvas-relations`.

.. _usage-canvas-arrange:

Arrange cards and tables
------------------------

By default nothing on the canvas can be moved. Click :guilabel:`Arrange` to
switch Arrange mode on:

-   Drag a card to move it.
-   Drag the header of a zone to move the whole table.

Cards keep a distance to each other and stay in their table. Tables keep a
distance to each other. Arrange needs a zoom of 75 % or more.

Without dragging: select a card and click :guilabel:`Move` in the selection
bar. Move the card with the arrow keys (:kbd:`Shift` for larger steps).
:kbd:`Enter` drops it, :kbd:`Escape` puts it back. A click on the canvas
places it there instead. A zone has the same button in its header. It is
always there in Arrange mode: in a narrow zone the title is shortened for it.

The arrangement is saved as you go, also when you leave the page or edit a
record right after a move. It belongs to you and to this page.
Other users have their own. The canvas of all tables and the canvas of a
single table are arranged separately.

Records that are created later appear below the arranged cards of their
table. A card you placed is never moved for you.

:guilabel:`Reset arrangement` appears in Arrange mode once an arrangement
is saved. After a confirmation everything returns to the automatic layout.
This cannot be undone.

Arranging is not sorting. It does not change the order of records in the
other views or in the frontend.

:guilabel:`Arrange` is missing when an integrator has switched it off, see
:ref:`configuration-canvas-arrangements`.

.. _usage-canvas-filter:

Quick filter and state chips
----------------------------

Type into :guilabel:`Filter cards` to find cards on the canvas. Cards that
do not contain the text step back. The text is searched in the title, the
fields shown on the card and the ID. The field shows the number of matches,
and so does each zone header.

:kbd:`Enter` selects the next match and scrolls to it, :kbd:`Shift` +
:kbd:`Enter` the previous one. :kbd:`Escape` clears the filter.

The state chips next to the field work the same way: click
:guilabel:`Hidden` to make every card step back that is not hidden. Several
chips can be on at once.

The quick filter moves nothing and removes nothing. It only knows the cards
on the canvas. To search all records of a page, use the search of the
module or the record filters, see :ref:`usage-filter-records`.

.. _usage-canvas-zoom:

Zoom, scrolling and keys
------------------------

The surface scrolls like any panel: with the wheel, the trackpad or the
scrollbars. Drag the background to move it by hand.

Zoom with the buttons at the bottom right of the surface, or hold
:kbd:`Ctrl` (:kbd:`Cmd` on a Mac) and turn the wheel. The zoom ranges from
25 % to 150 %. The button with the percentage returns to 100 %. The last
button fits everything into view.

Below 75 % a card shows its title, ID and state only. Below 45 % it is a
block in the colour of its state with the title.

Keys, while the focus is in the canvas and not in a text field:

..  list-table::
    :header-rows: 1

    *   -   Key
        -   Action
    *   -   :kbd:`+` and :kbd:`-`
        -   Zoom in and out
    *   -   :kbd:`0`
        -   Zoom to 100 %
    *   -   :kbd:`F`
        -   Fit everything into view
    *   -   :kbd:`/`
        -   Go to the quick filter
    *   -   :kbd:`Tab`
        -   Go to the next card. Each card is one stop.
    *   -   :kbd:`Enter` on a card
        -   Edit the record
    *   -   :kbd:`Space` on a card
        -   Select the card and go to its actions
    *   -   :kbd:`Escape`
        -   Return from the actions to the card, deselect, clear the filter

.. _usage-canvas-narrow:

Narrow screens
--------------

The canvas needs a module area of at least 768 px. Below that the tables
are shown as a grid of cards, with a notice and a link to the List view.
Every card then carries its own actions. Close the page tree or widen the
window to get the canvas back.

.. _usage-canvas-workspaces:

In a workspace
--------------

The canvas shows the records as the workspace has them. Cards carry the
workspace state, and the chip :guilabel:`Changed in workspace` finds them.
Hiding or showing a record changes it in the workspace. Its card shows the
new visibility at once, and the state :guilabel:`Changed` when the canvas is
loaded the next time.
Relations follow the workspace: an assignment removed there is not drawn.
One known exception is described in
:ref:`known-problems-canvas-relations-workspace-local-mm`.

An arrangement is the same in LIVE and in every workspace.

.. _usage-toggle-visibility:

Toggle visibility
=================

Grid, Compact, and Teaser views provide inline hide/show actions for
records that have a TCA disabled field. The Canvas view has the same action
in its selection bar. These actions use TYPO3's core
``record_toggle_visibility`` AJAX endpoint.

The JavaScript request is sent through TYPO3's backend
``sudoModeInterceptor`` middleware. If TYPO3 protects the affected table or
field with a password/sudo confirmation, for example for backend users or
backend user groups, the Core confirmation flow is shown before the
visibility change continues.

After a successful toggle, the visibility button, record styling, and hidden
badge update immediately. Changes to page visibility also refresh the page
tree.

.. _usage-sort-records:

Sort and reorder records
========================

Tables with a TCA ``sortby`` field support manual drag-and-drop
reordering. Use the sorting mode toggle to switch to field-based sorting
when you need to order records by a specific visible column.

.. _usage-workspaces:

Work in workspaces
==================

The alternative views respect TYPO3 workspace restrictions and overlay
records with :php:`BackendUtility::workspaceOL()` before rendering.
Workspace changes are displayed with state colors for new, modified,
moved, and deleted records.

Search and configured filters work on the record as the workspace shows it.
A word added only in a draft record, for example, is found in the workspace
although the live record does not contain it yet.

Physical files remain a TYPO3 platform limitation: FAL binaries are not
workspace-versioned. Upload new files with unique names when preparing
workspace changes that involve images or documents.
