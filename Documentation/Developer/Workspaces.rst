..  include:: /Includes.rst.txt

.. _workspaces:

==========
Workspaces
==========

The extension is workspace-aware. Every record fetched by the alternative
view modes is filtered through a :php:`WorkspaceRestriction` and overlaid
with :php:`BackendUtility::workspaceOL()` before the template renders it.
Workspace state is propagated to the grid as a colour hint on each card.

Record filters (in every view, including the classic List View) as well as
search, counts, and sorting in the alternative views are evaluated directly in
SQL using overlay-aware sub-selects (:php:`WorkspaceOverlaySqlUtility`). This
keeps SQL ``COUNT(*)``, ``ORDER BY``, and ``LIMIT``/``OFFSET`` pagination
accurate without fetching and overlaying all matching rows in PHP, and ensures
LIVE and workspaces share the same database comparison semantics.

.. _workspaces-state-mapping:

State mapping
=============

TYPO3 v14 uses three :sql:`t3ver_state` values for workspace versions.
The extension maps them to UI states as follows:

.. list-table::
    :header-rows: 1
    :widths: 20 40 40

    *   -   :sql:`t3ver_state`
        -   Core meaning
        -   UI hint

    *   -   :sql:`1`
        -   New record created in the workspace
        -   :guilabel:`new` — blue badge

    *   -   :sql:`2`
        -   Delete placeholder
        -   :guilabel:`deleted` — red badge

    *   -   :sql:`4`
        -   Move pointer
        -   :guilabel:`move` — cyan badge

    *   -   :sql:`0` with :sql:`t3ver_oid > 0`
        -   Modified record (workspace version of live)
        -   :guilabel:`changed` — purple badge

The legacy :sql:`t3ver_state = 3` (old "move placeholder") was removed in
TYPO3 v11 and is not handled.

.. _workspaces-api:

Canonical API usage
===================

The service resolves the active workspace through the
:php:`\TYPO3\CMS\Core\Context\Context` aspect — not via the historical
:php:`$GLOBALS['BE_USER']->workspace` property:

..  code-block:: php
    :caption: Classes/Service/RecordGridDataProvider.php

    $workspaceId = $this->context->getPropertyFromAspect('workspace', 'id', 0);

The same workspace id is used for the restriction:

..  code-block:: php
    :caption: Applying the restriction

    $queryBuilder->getRestrictions()
        ->removeAll()
        ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
        ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $workspaceId));

.. _workspaces-search-filter:

Search and filter evaluation
============================

Both LIVE and workspace requests evaluate record filters in SQL via
:php:`RecordFilterQueryListener` and :php:`RecordFilterQueryService`. When a
workspace is active on a workspace-aware table,
:php:`WorkspaceOverlaySqlUtility` wraps a predicate ``C`` into two branches:

1.  a live row without a non-deleted version in workspace ``W`` (including new
    records and move pointers in ``W``) that satisfies ``C``; or
2.  a live row whose non-deleted, non-moved version in workspace ``W``
    satisfies ``C`` (correlated via ``t3ver_oid`` without ``pid`` narrowing,
    since live moves do not relocate existing versions).

Connected translations are evaluated in a separate outer-level ``IN``
sub-select comparing the parent's live UID against each selected, permitted
translation's overlaid workspace state. Category ``EXISTS`` sub-selects
correlate on ``<table>.uid`` so versions automatically query their own
``sys_category_record_mm`` relations rather than the live row's relations.

In the alternative views, :php:`AlternativeDatabaseRecordList` applies the
same SQL rules to:

*   **Search** (:php:`makeSearchString()`): reuses Core's
    :php:`makeSearchConstraints()` (schema-based searchable fields and sub-type
    checks), wraps direct constraints with workspace overlay SQL, evaluates
    connected translations separately, and compares numeric search terms
    against the displayed UID (``shownUid``) at the outer level;
*   **Counts**: excludes live rows that have a move pointer in ``W`` and limits
    ``pages`` to ``l10n_parent = 0`` so counts match displayed rows;
*   **Sorting**: rewrites explicit and default ``ORDER BY`` clauses with
    ``CASE WHEN EXISTS (...) THEN (SELECT ... LIMIT 1) ELSE ... END`` (so
    clearing a nullable column to ``NULL`` in a workspace does not fall back to
    the live value) and adds a deterministic ``shownUid`` tie-breaker.

The classic List View receives the same overlay-aware SQL for record filters
and keeps TYPO3 Core's native search box.

.. _workspaces-known-limitations:

Known limitations
=================

..  warning::

    Physical files under :file:`fileadmin/` are **not** versioned by
    TYPO3. Thumbnails shown in workspace mode are always the live binary.
    Upload new files with unique names when preparing workspace changes
    rather than overwriting existing files.

..  note::

    The extension does not expose publish or stage buttons. Records are
    published through the standard TYPO3 Workspaces module.
