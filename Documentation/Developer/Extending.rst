..  include:: /Includes.rst.txt

.. _extending:

=========
Extending
=========

This chapter explains how developers can customize and extend the
Records List Types extension.

.. _extending-view-variables:

Modify view variables
=====================

Before rendering any alternative view mode (built-in or custom),
:php:`Webconsulting\\RecordsListTypes\\Controller\\RecordListController`
dispatches :php:`Webconsulting\\RecordsListTypes\\Event\\ModifyRecordViewVariablesEvent`.
Listeners can inspect the active view mode, page ID, selected table (empty in
all-tables mode), request, and prepared variables, and add, replace, or remove
variables before they are assigned to the Fluid template:

..  code-block:: php
    :caption: Classes/EventListener/CustomViewVariablesListener.php

    <?php

    declare(strict_types=1);

    namespace YourVendor\YourExtension\EventListener;

    use TYPO3\CMS\Core\Attribute\AsEventListener;
    use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;

    #[AsEventListener(
        identifier: 'your-extension/custom-view-variables',
        event: ModifyRecordViewVariablesEvent::class,
    )]
    final class CustomViewVariablesListener
    {
        public function __invoke(ModifyRecordViewVariablesEvent $event): void
        {
            if ($event->getViewMode() !== 'myview') {
                return;
            }

            $event->setVariable('customSummary', [
                'pageId' => $event->getPageId(),
                'table' => $event->getTable(),
            ]);
        }
    }

Available methods on :php:`ModifyRecordViewVariablesEvent`:

-   ``getViewMode(): string``
-   ``getPageId(): int``
-   ``getTable(): string`` (empty string in all-tables mode)
-   ``getRequest(): ServerRequestInterface``
-   ``getVariables(): array`` / ``setVariables(array $variables): void``
-   ``getVariable(string $name): mixed`` / ``hasVariable(string $name): bool``
-   ``setVariable(string $name, mixed $value): void`` / ``removeVariable(string $name): void``

.. _extending-actions:

Custom record actions
=====================

The built-in card templates render TYPO3 v14 edit URLs and DataHandler based
actions from the view data prepared by
:php:`Webconsulting\\RecordsListTypes\\Controller\\RecordListController`.

For TYPO3 Core list-module actions, use
``ModifyRecordListRecordActionsEvent`` as usual:

..  code-block:: php
    :caption: Classes/EventListener/CustomRecordActionListener.php

    <?php

    declare(strict_types=1);

    namespace YourVendor\YourExtension\EventListener;

    use TYPO3\CMS\Backend\RecordList\Event\ModifyRecordListRecordActionsEvent;
    use TYPO3\CMS\Core\Attribute\AsEventListener;

    #[AsEventListener]
    final class CustomRecordActionListener
    {
        public function __invoke(
            ModifyRecordListRecordActionsEvent $event,
        ): void {
            if ($event->getTable() === 'tx_yourext_domain_model_item') {
                $event->setAction(
                    action: '<a href="..." title="My Action">...</a>',
                    actionName: 'myCustomAction',
                    group: 'primary',
                    after: 'edit',
                );
            }
        }
    }

..  note::

    ``ModifyRecordListRecordActionsEvent`` customizes the standard List View.
    Grid, Compact, and Teaser do not render arbitrary Core action fragments.
    Add custom card actions in a custom Fluid template configured via Page
    TSconfig, or expose the needed action URLs in your own view data.

.. _extending-thumbnails:

Custom thumbnail logic
======================

Configure the FAL field used for previews in Page TSconfig:

..  code-block:: typoscript
    :caption: Page TSconfig

    mod.web_list.gridView.table.tx_yourext_domain_model_item {
        imageField = image
        preview = 1
    }

For different presentation, register a :ref:`custom view type
<custom-view-types>` with your own Fluid template. The internal
:php:`ThumbnailService` is final and cannot be replaced by a subclass.

.. _extending-disable:

Disable views for specific pages
=================================

Via TSconfig
------------

..  code-block:: typoscript
    :caption: Page TSconfig

    [page["uid"] == 123]
        mod.web_list.viewMode.allowed = list
    [end]

Via event listener
------------------

Listen to ``ModifyButtonBarEvent`` and conditionally remove the
toggle buttons:

..  code-block:: php
    :caption: Classes/EventListener/ConditionalGridViewListener.php

    <?php

    declare(strict_types=1);

    namespace YourVendor\YourExtension\EventListener;

    use TYPO3\CMS\Backend\Template\Components\ButtonBar;
    use TYPO3\CMS\Backend\Template\Components\ModifyButtonBarEvent;
    use TYPO3\CMS\Core\Attribute\AsEventListener;
    use Webconsulting\RecordsListTypes\EventListener\GridViewButtonBarListener;

    #[AsEventListener(
        after: GridViewButtonBarListener::class,
    )]
    final class ConditionalGridViewListener
    {
        public function __invoke(ModifyButtonBarEvent $event): void
        {
            if ($this->shouldHideGridView()) {
                $buttons = $event->getButtons();
                unset(
                    $buttons[ButtonBar::BUTTON_POSITION_RIGHT][1],
                );
                $event->setButtons($buttons);
            }
        }

        private function shouldHideGridView(): bool
        {
            return false;
        }
    }

.. _extending-css:

CSS customization
=================

Override styles in your extension:

..  code-block:: css
    :caption: EXT:your_extension/Resources/Public/Css/custom.css

    .recordlist-gridview-card {
        border-radius: 12px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
    }

..  important::

    Always use CSS custom properties for colors to maintain dark mode
    compatibility:

    ..  code-block:: css

        .my-element {
            /* Correct: adapts to dark mode */
            background-color: var(--bs-body-bg);
            color: var(--bs-body-color);

            /* Wrong: breaks dark mode */
            /* background-color: #ffffff; */
        }

.. _extending-javascript:

JavaScript
==========

The shared action module is a Lit custom element. Custom templates that
need drag-and-drop, record actions, sorting, pagination input handling,
compact-view scroll shadows, or client-side search must wrap their
rendered content:

..  code-block:: html
    :caption: Resources/Private/Templates/MyView.html

    <records-list-types-actions>
        <!-- custom view markup -->
    </records-list-types-actions>

.. _extending-troubleshooting:

Troubleshooting
===============

Grid View toggle not appearing
-------------------------------

1.  Ensure the extension is activated
2.  Check that ``mod.web_list.viewMode.allowed`` includes at least
    two view modes
3.  Clear all caches

Thumbnails not showing
----------------------

1.  Verify the ``imageField`` in TSconfig points to a valid FAL field
2.  Ensure ``preview = 1`` is set for the table
3.  Check that the records have images attached
