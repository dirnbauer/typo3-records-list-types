#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Renders the static demo pages of the canvas view.
 *
 * The pages are not written by hand: this script runs the real templates
 * (Resources/Private/Templates/CanvasView.html and its partials) through
 * standalone Fluid with the fixture data below, so the markup of the demo is
 * the markup the backend will emit. The four view helpers that need a running
 * TYPO3 (f:translate, f:sanitize.html, f:format.crop, core:icon) have small
 * stand-ins that produce the same HTML.
 *
 *   php Build/Development/canvas-demo/render.php              writes index.html, single.html and empty.html
 *   php Build/Development/canvas-demo/render.php --check      fails when they are out of date
 *   php Build/Development/canvas-demo/render.php --perf       writes perf.html (300 cards, 600 links)
 *   php Build/Development/canvas-demo/render.php --language=de
 *
 * See README.md in this directory.
 */

namespace {
    // Fluid, and the icons and labels of the core, come from the dev dependencies.
    if (!is_file(__DIR__ . '/../../../vendor/autoload.php')) {
        fwrite(STDERR, "Run composer install first: the demo is rendered with Fluid and uses the core icons and labels.\n");
        exit(1);
    }
    require __DIR__ . '/../../../vendor/autoload.php';
}

namespace Webconsulting\RecordsListTypes\Demo\ViewHelpers {
    use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
    use Webconsulting\RecordsListTypes\Demo\Labels;

    /** Stand-in for TYPO3's f:translate: label from the catalog, ICU arguments, escaped output. */
    final class TranslateViewHelper extends AbstractViewHelper
    {
        protected $escapeChildren = false;

        public function initializeArguments(): void
        {
            $this->registerArgument('key', 'string', 'domain:id');
            $this->registerArgument('arguments', 'array', 'ICU arguments', false, []);
        }

        public function render(): string
        {
            return Labels::translate((string)$this->arguments['key'], (array)$this->arguments['arguments']);
        }
    }
}

namespace Webconsulting\RecordsListTypes\Demo\ViewHelpers\Format {
    use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

    /** Stand-in for TYPO3's f:format.crop. */
    final class CropViewHelper extends AbstractViewHelper
    {
        protected $escapeOutput = false;

        public function initializeArguments(): void
        {
            $this->registerArgument('maxCharacters', 'int', '', true);
            $this->registerArgument('append', 'string', '', false, '&hellip;');
        }

        public function render(): string
        {
            $text = html_entity_decode((string)$this->renderChildren(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $max = (int)$this->arguments['maxCharacters'];
            if (mb_strlen($text) <= $max) {
                return htmlspecialchars($text);
            }
            $cut = mb_substr($text, 0, $max);
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space > $max / 2) {
                $cut = mb_substr($cut, 0, $space);
            }

            return htmlspecialchars($cut) . htmlspecialchars((string)$this->arguments['append']);
        }
    }
}

namespace Webconsulting\RecordsListTypes\Demo\ViewHelpers\Sanitize {
    use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

    /** Stand-in for TYPO3's f:sanitize.html: the fixture fragments are trusted. */
    final class HtmlViewHelper extends AbstractViewHelper
    {
        protected $escapeChildren = false;
        protected $escapeOutput = false;

        public function initializeArguments(): void
        {
            $this->registerArgument('build', 'string', '', false, 'default');
        }

        public function render(): string
        {
            return (string)$this->renderChildren();
        }
    }
}

namespace Webconsulting\RecordsListTypes\Demo\CoreViewHelpers {
    use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
    use Webconsulting\RecordsListTypes\Demo\Icons;

    /** Stand-in for core:icon: the markup of TYPO3's Icon::render(). */
    final class IconViewHelper extends AbstractViewHelper
    {
        protected $escapeOutput = false;

        public function initializeArguments(): void
        {
            $this->registerArgument('identifier', 'string', '', true);
            $this->registerArgument('size', 'string', '', false, 'small');
        }

        public function render(): string
        {
            return Icons::render((string)$this->arguments['identifier'], (string)$this->arguments['size']);
        }
    }
}

namespace Webconsulting\RecordsListTypes\Demo {
    use TYPO3Fluid\Fluid\Core\ViewHelper\ViewHelperResolver;
    use TYPO3Fluid\Fluid\Core\ViewHelper\ViewHelperResolverDelegateInterface;
    use TYPO3Fluid\Fluid\View\TemplateView;

    const ROOT = __DIR__ . '/../../..';
    /** From the demo directory to the repository root; the pages are served from there. */
    const BASE = '../../../';

    /** Answers the TYPO3 namespaces the templates declare with the stand-ins above. */
    final class DemoViewHelperResolver extends ViewHelperResolver
    {
        public function __construct()
        {
            parent::addNamespace('f', __NAMESPACE__ . '\\ViewHelpers');
            parent::addNamespace('core', __NAMESPACE__ . '\\CoreViewHelpers');
        }

        public function addNamespace(string $identifier, string|array|ViewHelperResolverDelegateInterface|null $phpNamespace): void
        {
            if (!in_array($identifier, ['f', 'core'], true)) {
                parent::addNamespace($identifier, $phpNamespace);
            }
        }

        public function addLocalNamespace(string $identifier, ?string $phpNamespace): void
        {
            if (!in_array($identifier, ['f', 'core'], true)) {
                parent::addLocalNamespace($identifier, $phpNamespace);
            }
        }
    }

    /** Labels of the extension (XLIFF 2.0) and the few core labels the partials use (XLIFF 1.2). */
    final class Labels
    {
        public static string $language = 'en';
        /** @var array<string, array<string, string>> */
        private static array $catalogs = [];

        /**
         * @param array<string, mixed> $arguments
         */
        public static function translate(string $reference, array $arguments = []): string
        {
            [$domain, $key] = str_contains($reference, ':') ? explode(':', $reference, 2) : ['', $reference];
            $label = self::catalog($domain)[$key] ?? null;
            if ($label === null) {
                throw new \RuntimeException('Unknown label "' . $reference . '"', 1765100001);
            }
            if ($arguments === []) {
                return $label;
            }
            $formatted = \MessageFormatter::formatMessage(self::$language, $label, $arguments);
            if ($formatted === false) {
                throw new \RuntimeException('Label "' . $reference . '" is not a valid ICU message', 1765100002);
            }

            return $formatted;
        }

        /**
         * The labels the backend exports to TYPO3.lang for the two scripts.
         *
         * @return array<string, string>
         */
        public static function forJavaScript(): array
        {
            $prefixes = ['drag.', 'action.', 'notification.', 'a11y.', 'pagination.', 'state.', 'workspace.', 'canvas.'];
            $labels = array_filter(
                self::catalog('records_list_types.messages'),
                static fn(string $key): bool => array_filter($prefixes, static fn(string $prefix): bool => str_starts_with($key, $prefix)) !== [],
                ARRAY_FILTER_USE_KEY,
            );
            $labels['labels.no_title'] = self::translate('core.core:labels.no_title');

            return $labels;
        }

        /**
         * @return array<string, string>
         */
        private static function catalog(string $domain): array
        {
            if (isset(self::$catalogs[$domain])) {
                return self::$catalogs[$domain];
            }
            $labels = [];
            if ($domain === 'records_list_types.messages') {
                $file = ROOT . '/Resources/Private/Language/' . (self::$language === 'en' ? '' : self::$language . '.') . 'locallang.xlf';
                $xml = simplexml_load_file($file);
                if ($xml === false) {
                    throw new \RuntimeException('Cannot read ' . $file, 1765100003);
                }
                $xml->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:2.0');
                foreach ($xml->xpath('//x:unit') ?: [] as $unit) {
                    $text = self::$language === 'en' ? (string)$unit->segment->source : (string)$unit->segment->target;
                    $labels[(string)$unit['id']] = $text;
                }
            } elseif (str_starts_with($domain, 'core.')) {
                $file = ROOT . '/vendor/typo3/cms-core/Resources/Private/Language/locallang_' . substr($domain, 5) . '.xlf';
                $xml = is_file($file) ? simplexml_load_file($file) : false;
                if ($xml === false) {
                    throw new \RuntimeException('Cannot read the core catalog of "' . $domain . '"; run composer install', 1765100004);
                }
                foreach ($xml->file->body->{'trans-unit'} as $unit) {
                    $labels[(string)$unit['id']] = (string)$unit->source;
                }
            }

            return self::$catalogs[$domain] = $labels;
        }
    }

    /** Icons as TYPO3 renders them: a sprite reference, or an image for a flag. */
    final class Icons
    {
        /** @var array{icons: array<string, array{sprite?: string}>, aliases: array<string, string>}|null */
        private static ?array $registry = null;

        public static function render(string $identifier, string $size): string
        {
            $id = htmlspecialchars($identifier);
            $markup = '';
            if (str_starts_with($identifier, 'flags-')) {
                $markup = '<img src="' . BASE . 'vendor/typo3/cms-core/Resources/Public/Icons/Flags/' . htmlspecialchars(substr($identifier, 6)) . '.webp" width="16" height="16" alt="" />';
            } else {
                $registry = self::registry();
                $resolved = $registry['aliases'][$identifier] ?? $identifier;
                $sprite = $registry['icons'][$resolved]['sprite'] ?? null;
                if ($sprite === null) {
                    throw new \RuntimeException('Unknown icon "' . $identifier . '"', 1765100005);
                }
                $markup = '<svg class="icon-color"><use xlink:href="' . BASE . 'vendor/typo3/cms-core/Resources/Public/Icons/T3Icons/' . htmlspecialchars($sprite) . '" /></svg>';
            }

            return '<span class="t3js-icon icon icon-size-' . htmlspecialchars($size) . ' icon-state-default icon-' . $id . '" data-identifier="' . $id . '" aria-hidden="true">'
                . "\n\t" . '<span class="icon-markup">' . "\n" . $markup . "\n\t" . '</span>' . "\n\t\n" . '</span>';
        }

        /**
         * @return array{icons: array<string, array{sprite?: string}>, aliases: array<string, string>}
         */
        private static function registry(): array
        {
            if (self::$registry === null) {
                $file = ROOT . '/vendor/typo3/cms-core/Resources/Public/Icons/T3Icons/icons.json';
                if (!is_file($file)) {
                    throw new \RuntimeException('The core icons are missing; run composer install', 1765100006);
                }
                self::$registry = json_decode((string)file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            }

            return self::$registry;
        }
    }

    /**
     * Fixture data in the shape of the data contract between the PHP side and
     * the template. Deterministic: no clock, no randomness.
     */
    final class Fixture
    {
        private const PAGE = 42;

        private const NEWS_TITLES = [
            'Summer festival opens with a record crowd',
            'City council approves the new cycle lanes',
            'Ärger im Büro: Umzug verzögert sich',
            'Library extends its opening hours',
            'Local team wins the regional cup after extra time and a dramatic penalty shoot-out',
            'Museum night',
            'Roadworks on the ring road start in March',
            'Interview: the baker who never sleeps',
            'Harbour ferry gets an electric drive',
            'School gardens: what grows in autumn',
            'Volunteers wanted for the river clean-up',
            'Opinion: why the market square needs trees',
            'Weather warning for the weekend',
            'New playground at the old station',
            'Choir celebrates its 100th anniversary',
            'Recycling centre changes its schedule',
            'Art students paint the underpass',
            'Hospital opens a second emergency entrance',
            'Farmers market moves indoors for winter',
            'Bus line 12 runs every ten minutes',
            'Open day at the fire station',
            'Reading week in all primary schools',
            'Swimming pool closes for renovation',
            'A walk through the old town at night',
        ];

        private const TEASERS = [
            'More than 12 000 visitors came to the opening weekend. The organisers plan a second stage for next year.',
            'After two years of debate the council voted with a clear majority.',
            'Der Umzug in das neue Gebäude verschiebt sich um drei Wochen.',
            'From October the reading rooms stay open until 22:00 on weekdays.',
            'What a final.',
            '',
            'Expect diversions between the north junction and the harbour bridge until June.',
            'He starts at two in the morning and has not missed a day in thirty years.',
        ];

        private const CATEGORIES = ['Local', 'Sports', 'Culture', 'Politics', 'Traffic', 'Education', 'Health', 'Opinion', 'Archive'];
        private const TAGS = ['festival', 'council', 'cycling', 'library', 'football', 'museum', 'roadworks', 'interview', 'harbour', 'school', 'river', 'market', 'weather', 'playground'];
        private const AUTHORS = ['Anna Berger', 'Jonas Reiter', 'Mira Costa', 'Paul Lindner', 'Sofia Novak', 'Tim Wagner', 'Lena Hofer', 'David Kern', 'Eva Brandt', 'Noah Fischer', 'Clara Maier', 'Felix Auer'];

        /** @var array<int, array{string, string, string}> */
        private array $links = [];
        /** @var array<string, array<string, mixed>> record by card id */
        private array $index = [];

        /**
         * The all-tables canvas of a storage folder: five tables, 59 cards.
         *
         * @return array<string, mixed> Variables of the view.
         */
        public function overview(): array
        {
            $news = $this->news(24);
            $categories = $this->simple('sys_category', self::CATEGORIES, 'mimetypes-x-sys_category', 100);
            $tags = $this->simple('tx_news_domain_model_tag', self::TAGS, 'actions-tag', 200);
            $authors = $this->authors();
            $this->relate($news, $categories, $tags, $authors);

            $zones = [
                $this->zone('tx_news_domain_model_news', 'News', 'actions-newspaper', $news, 46, ['filterCount' => 0]),
                $this->zone('sys_category', 'Categories', 'mimetypes-x-sys_category', $categories, count($categories)),
                $this->zone('tx_news_domain_model_tag', 'Tags', 'actions-tag', $tags, count($tags), ['providerFiltered' => true]),
                $this->zone('tx_news_domain_model_author', 'Authors', 'status-user-backend', $authors, count($authors)),
                $this->zone('fe_users', 'Website users', 'status-user-frontend', [], 0, ['filterCount' => 2]),
            ];

            return $this->variables($zones, [
                'scope' => '*',
                'isSingleTable' => false,
                // Part of one zone was arranged by hand; two categories were created afterwards.
                'positions' => [
                    'sys_category:101' => [0, 0],
                    'sys_category:102' => [296, 0],
                    'sys_category:103' => [592, 48],
                    'sys_category:104' => [0, 120],
                    'sys_category:105' => [296, 120],
                    'sys_category:106' => [592, 168],
                    'sys_category:107' => [888, 96],
                ],
                'hasSavedLayout' => true,
            ], [
                [
                    'severity' => 'info',
                    'text' => 'Demo data. Nothing is saved: the stand-in for the server answers every request and lists it at the bottom of this page.',
                    'links' => [['label' => 'How this page is built', 'url' => 'README.md']],
                ],
            ]);
        }

        /**
         * The single-table canvas: one zone, the filter panel above the surface, pagination.
         *
         * @return array<string, mixed>
         */
        public function singleTable(): array
        {
            $news = $this->news(12);
            $this->relate($news, [], [], []);
            // News related to news, so the single table has lines of its own.
            foreach ([[0, 3], [0, 7], [2, 5], [4, 9], [6, 1], [8, 11]] as [$from, $to]) {
                $this->links[] = [$news[$from]['cardId'], $news[$to]['cardId'], 'Related news'];
            }
            $zone = $this->zone('tx_news_domain_model_news', 'News', 'actions-newspaper', $news, 46, [
                'filterCount' => 1,
                'filterPanel' => true,
                'singleTable' => true,
            ]);

            return $this->variables([$zone], [
                'scope' => 'tx_news_domain_model_news',
                'isSingleTable' => true,
                'positions' => [],
                'hasSavedLayout' => false,
            ], []) + ['currentTable' => 'tx_news_domain_model_news'];
        }

        /**
         * A page without records: the notice of the other views, no surface.
         *
         * @return array<string, mixed>
         */
        public function emptyPage(): array
        {
            return $this->variables([], ['scope' => '*', 'isSingleTable' => false, 'positions' => [], 'hasSavedLayout' => false], []);
        }

        /**
         * 300 cards and 600 links for the performance measurement.
         *
         * @return array<string, mixed>
         */
        public function performance(): array
        {
            $zones = [];
            $all = [];
            foreach (['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta'] as $number => $name) {
                $table = 'tx_demo_' . $name;
                $records = [];
                for ($i = 0; $i < 50; $i++) {
                    $source = $this->news(1, $number * 1000 + $i, $table)[0];
                    $source['title'] = ucfirst($name) . ' ' . ($i + 1) . ': ' . self::NEWS_TITLES[($i + $number) % count(self::NEWS_TITLES)];
                    $source['searchText'] = $source['title'] . ' ' . $source['uid'];
                    $records[] = $source;
                    $all[] = $source['cardId'];
                }
                $zones[] = ['table' => $table, 'title' => ucfirst($name), 'records' => $records];
            }
            for ($i = 0; $i < 600; $i++) {
                $from = $all[($i * 7) % 300];
                $to = $all[($i * 13 + 5 + intdiv($i, 300) * 31) % 300];
                $this->links[] = [$from, $to, 'Related'];
            }
            $built = [];
            foreach ($zones as $zone) {
                $built[] = $this->zone($zone['table'], $zone['title'], 'mimetypes-x-content-text', $zone['records'], 50);
            }

            return $this->variables($built, ['scope' => '*', 'isSingleTable' => false, 'positions' => [], 'hasSavedLayout' => false], []);
        }

        /**
         * @param array<int, array<string, mixed>> $zones
         * @param array<string, mixed> $config
         * @param array<int, array<string, mixed>> $notices
         * @return array<string, mixed>
         */
        private function variables(array $zones, array $config, array $notices): array
        {
            // Relation counts and the text alternative of the lines, as the server prepares them.
            $links = array_values(array_unique($this->links, SORT_REGULAR));
            foreach ($zones as &$zone) {
                foreach ($zone['records'] as &$record) {
                    $related = [];
                    $count = 0;
                    foreach ($links as [$from, $to, $label]) {
                        if ($from === $record['cardId'] && isset($this->index[$to])) {
                            $related[$label][] = $this->index[$to]['title'];
                            $count++;
                        } elseif ($to === $record['cardId'] && isset($this->index[$from])) {
                            $related['Used by'][] = $this->index[$from]['title'];
                            $count++;
                        }
                    }
                    $record['relationCount'] = $count;
                    $record['related'] = [];
                    foreach ($related as $label => $titles) {
                        $record['related'][] = ['label' => $label, 'titles' => $titles];
                    }
                }
                unset($record);
            }
            unset($zone);

            return [
                'pageId' => self::PAGE,
                'tableData' => array_column($zones, 'table'),
                'currentTable' => '',
                'searchTerm' => '',
                'viewMode' => 'canvas',
                'viewConfig' => [],
                'clipboardEnabled' => false,
                'canvas' => [
                    'config' => $config + [
                        'pageId' => self::PAGE,
                        'userId' => 1,
                        'inWorkspace' => false,
                        'versionedTables' => ['tx_news_domain_model_news', 'sys_category', 'tt_content'],
                        'canArrange' => true,
                        'saveUrl' => 'demo-api/save',
                        'resetUrl' => 'demo-api/reset',
                        'relationsMode' => 'selected',
                        'links' => $links,
                    ],
                    'zones' => $zones,
                    'notices' => $notices,
                    'activeFilterCount' => array_sum(array_map(static fn(array $zone): int => $zone['filters']['activeCount'], $zones)),
                    'resetAllFiltersUrl' => '#reset-all-filters',
                    'listViewUrl' => '#list-view',
                ],
            ];
        }

        /**
         * @param array<int, array<string, mixed>> $records
         * @param array<string, mixed> $options
         * @return array<string, mixed>
         */
        private function zone(string $table, string $title, string $icon, array $records, int $total, array $options = []): array
        {
            $single = (bool)($options['singleTable'] ?? false);
            $filterCount = (int)($options['filterCount'] ?? -1);
            $summary = ['visible' => 0, 'hidden' => 0, 'scheduled' => 0, 'expired' => 0, 'workspace' => 0];
            foreach ($records as $record) {
                $summary[$record['state']]++;
                $summary['workspace'] += $record['workspaceState'] !== '' ? 1 : 0;
            }
            $url = '#table-' . $table;
            $filters = [
                'visible' => (bool)($options['filterPanel'] ?? false),
                'tableName' => $table,
                'items' => [
                    ['id' => 'title', 'type' => 'text', 'label' => 'Title', 'value' => $filterCount > 0 ? 'festival' : '', 'placeholder' => 'Title, teaser'],
                    ['id' => 'hidden', 'type' => 'boolean', 'label' => 'Hidden', 'value' => '', 'options' => [
                        ['value' => '', 'label' => 'Any'], ['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No'],
                    ]],
                    ['id' => 'dateRange', 'type' => 'dateRange', 'label' => 'Date', 'fromValue' => '', 'toValue' => ''],
                ],
                'warnings' => [],
                'hiddenFields' => [['name' => 'id', 'value' => (string)self::PAGE], ['name' => 'displayMode', 'value' => 'canvas'], ['name' => 'table', 'value' => $table]],
                'formActionUrl' => $url,
                'resetUrl' => $url,
                'clearUrl' => $url,
                'activeCount' => max(0, $filterCount),
            ];
            $newLabel = 'Create new ' . $title;

            return [
                'id' => $table,
                'tableName' => $table,
                'title' => $title,
                'records' => $records,
                'shownCount' => count($records),
                'totalCount' => $total,
                'hasMore' => $total > count($records) && !$single,
                'moreCount' => $total - count($records),
                'moreUrl' => $url,
                'stateSummary' => $summary,
                'filters' => $filters,
                'filterUrl' => $filterCount >= 0 && !$single ? $url . '-filters' : '',
                'providerFiltered' => (bool)($options['providerFiltered'] ?? false),
                'table' => [
                    'tableName' => $table,
                    'tableLabel' => $title,
                    'tableIcon' => $icon,
                    'tableConfig' => ['hiddenField' => 'hidden'],
                    'tableHeading' => [
                        'label' => $title,
                        'recordCount' => $total,
                        'linkUrl' => $single ? '#all-tables' : $url,
                        'linkTitle' => Labels::translate('records_list_types.messages:' . ($single ? 'table.collapse' : 'table.expand')),
                        'iconIdentifier' => $single ? 'actions-view-table-collapse' : 'actions-view-table-expand',
                    ],
                    'singleTableUrl' => $url,
                    'clearTableUrl' => '#all-tables',
                    'actionButtons' => [
                        // What core's LinkButton renders for "new record".
                        'newRecordButton' => '<a href="#new-' . $table . '" class="btn btn-sm btn-default" title="' . htmlspecialchars($newLabel) . '" data-recordlist-action="new">'
                            . Icons::render('actions-plus', 'small') . ' ' . htmlspecialchars($newLabel) . '</a>',
                    ],
                    'emptyState' => [
                        'message' => Labels::translate('records_list_types.messages:noRecords.filtered'),
                        'resetUrl' => $url,
                        'resetLabel' => Labels::translate('records_list_types.messages:noRecords.resetAll'),
                    ],
                    'paginator' => ['numberOfPages' => $single ? 4 : 1, 'currentPageNumber' => 1, 'totalItems' => $total],
                    'pagination' => [
                        'startRecordNumber' => 1,
                        'endRecordNumber' => count($records),
                        'firstPageNumber' => 1,
                        'lastPageNumber' => 4,
                        'previousPageNumber' => null,
                        'nextPageNumber' => 2,
                    ],
                    'paginationUrl' => '?demo=1',
                ],
            ];
        }

        /**
         * News in every state: hidden, scheduled, expired, changed in the workspace,
         * with and without thumbnail, teaser, translations and edit permission.
         *
         * @return array<int, array<string, mixed>>
         */
        private function news(int $count, int $offset = 0, string $table = 'tx_news_domain_model_news'): array
        {
            $states = [3 => 'hidden', 8 => 'scheduled', 11 => 'expired', 14 => 'hidden', 17 => 'scheduled', 20 => 'expired', 22 => 'hidden'];
            $workspace = [1 => 'changed', 5 => 'new', 14 => 'changed', 19 => 'deleted', 21 => 'move'];
            $workspaceLabels = ['new' => 'New', 'changed' => 'Changed', 'move' => 'Moved', 'deleted' => 'Deleted'];
            $records = [];
            for ($i = 0; $i < $count; $i++) {
                $n = $i + $offset;
                $uid = 1 + $n;
                $title = self::NEWS_TITLES[$n % count(self::NEWS_TITLES)];
                $teaser = self::TEASERS[$n % count(self::TEASERS)];
                $state = $states[$n % 24] ?? 'visible';
                $workspaceState = $workspace[$n % 24] ?? '';
                $readOnly = $n % 24 === 9;
                $date = sprintf('%02d.%02d.2026', 1 + ($n * 5) % 27, 1 + ($n * 7) % 12);
                $record = $this->record($table, $uid, $n % 24 === 5 && $offset === 0 ? '' : $title, 'mimetypes-x-content-text', $state, [
                    'workspaceState' => $workspaceState,
                    'workspaceStateLabel' => $workspaceLabels[$workspaceState] ?? '',
                    'workspaceStateTitle' => $workspaceState === '' ? '' : 'Workspace state: ' . $workspaceLabels[$workspaceState],
                    'stateWhenShown' => $n % 24 === 14 ? 'scheduled' : ($state === 'hidden' ? 'visible' : $state),
                    'canEdit' => !$readOnly,
                    'thumbnailUrl' => $n % 3 === 0 ? self::thumbnail($n) : '',
                    'languageFlagIdentifier' => 'flags-gb',
                    'languageTitle' => 'English',
                    'isFreeTranslation' => $n % 24 === 16,
                    'orphanedLanguageWarning' => $n % 24 === 12 ? 'This record is in a language that is not available on this page.' : '',
                    'pid' => $n % 24 === 10 ? 57 : self::PAGE,
                ]);
                $record['displayValues'] = [
                    'title' => ['field' => 'title', 'label' => 'Title', 'type' => 'text', 'isLabelField' => true, 'raw' => $title, 'formatted' => $title, 'isEmpty' => false],
                    'datetime' => ['field' => 'datetime', 'label' => 'Date', 'type' => 'datetime', 'isLabelField' => false, 'raw' => 1, 'formatted' => $date, 'isEmpty' => false],
                    'teaser' => ['field' => 'teaser', 'label' => 'Teaser', 'type' => 'text', 'isLabelField' => false, 'raw' => $teaser, 'formatted' => $teaser, 'isEmpty' => $teaser === ''],
                ];
                $record['searchText'] = trim($title . ' ' . $date . ' ' . $teaser . ' ' . $uid);
                if ($n % 6 === 2) {
                    $record = $this->withTranslations($record, $n);
                }
                $records[] = $record;
            }

            return $records;
        }

        /**
         * @param list<string> $titles
         * @return array<int, array<string, mixed>>
         */
        private function simple(string $table, array $titles, string $icon, int $uidBase): array
        {
            $records = [];
            foreach ($titles as $i => $title) {
                $state = $table === 'sys_category' && $title === 'Archive' ? 'hidden' : 'visible';
                $record = $this->record($table, $uidBase + $i + 1, $title, $icon, $state, []);
                $record['displayValues'] = [
                    'title' => ['field' => 'title', 'label' => 'Title', 'type' => 'text', 'isLabelField' => true, 'raw' => $title, 'formatted' => $title, 'isEmpty' => false],
                ];
                $records[] = $record;
            }

            return $records;
        }

        /**
         * @return array<int, array<string, mixed>>
         */
        private function authors(): array
        {
            $records = [];
            foreach (self::AUTHORS as $i => $name) {
                $email = strtolower(str_replace(' ', '.', $name)) . '@example.org';
                $record = $this->record('tx_news_domain_model_author', 300 + $i + 1, $name, 'status-user-backend', $i === 7 ? 'expired' : 'visible', [
                    'workspaceState' => $i === 3 ? 'new' : '',
                    'workspaceStateLabel' => $i === 3 ? 'New' : '',
                    'workspaceStateTitle' => $i === 3 ? 'Workspace state: New' : '',
                ]);
                $record['displayValues'] = [
                    'name' => ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'isLabelField' => true, 'raw' => $name, 'formatted' => $name, 'isEmpty' => false],
                    'email' => ['field' => 'email', 'label' => 'Email', 'type' => 'email', 'isLabelField' => false, 'raw' => $email, 'formatted' => $email, 'isEmpty' => false],
                    'active' => ['field' => 'active', 'label' => 'Active', 'type' => 'boolean', 'isLabelField' => false, 'raw' => $i % 4 !== 0, 'formatted' => '', 'isEmpty' => false],
                ];
                $record['searchText'] = $name . ' ' . $email . ' ' . $record['uid'];
                $records[] = $record;
            }

            return $records;
        }

        /**
         * @param array<string, mixed> $extra
         * @return array<string, mixed>
         */
        private function record(string $table, int $uid, string $title, string $icon, string $state, array $extra): array
        {
            $canEdit = (bool)($extra['canEdit'] ?? true);
            unset($extra['canEdit']);
            $record = $extra + [
                'uid' => $uid,
                'pid' => self::PAGE,
                'tableName' => $table,
                'cardId' => $table . ':' . $uid,
                'title' => $title,
                'iconIdentifier' => $icon,
                'hidden' => $state === 'hidden',
                'state' => $state,
                'stateWhenShown' => $state === 'hidden' ? 'visible' : $state,
                'workspaceState' => '',
                'workspaceStateLabel' => '',
                'workspaceStateTitle' => '',
                'thumbnailUrl' => '',
                'languageFlagIdentifier' => '',
                'languageTitle' => '',
                'orphanedLanguageWarning' => '',
                'isFreeTranslation' => false,
                'translations' => [],
                'searchText' => $title . ' ' . $uid,
                'relationCount' => 0,
                'related' => [],
                'displayValues' => [],
                'editUrl' => '#edit-' . $table . '-' . $uid,
                'contextualEditUrl' => '#contextual-edit-' . $table . '-' . $uid,
                'permissions' => [
                    'canEdit' => $canEdit,
                    'canDelete' => $canEdit,
                    'canToggleVisibility' => $canEdit,
                    'canLocalize' => $canEdit,
                    'canCopy' => $canEdit,
                    'canHistory' => true,
                    'canShowInfo' => true,
                ],
            ];
            $this->index[$record['cardId']] = $record;

            return $record;
        }

        /**
         * @param array<string, mixed> $record
         * @return array<string, mixed>
         */
        private function withTranslations(array $record, int $n): array
        {
            $translated = [
                'state' => 'translated',
                'languageId' => 1,
                'languageTitle' => 'German',
                'languageFlagIdentifier' => 'flags-de',
                'title' => 'DE: ' . $record['title'],
                'hidden' => $n % 12 === 8,
                'workspaceState' => '',
                'editUrl' => '#edit-translation',
                'contextualEditUrl' => '#contextual-edit-translation',
                'permissions' => ['canEdit' => true, 'canLocalize' => false],
            ];
            $missing = [
                'state' => 'untranslated',
                'languageId' => 2,
                'languageTitle' => 'French',
                'languageFlagIdentifier' => 'flags-fr',
                'parentTable' => $record['tableName'],
                'parentUid' => $record['uid'],
                'permissions' => ['canEdit' => false, 'canLocalize' => true],
            ];
            $record['translations'] = [$translated, $missing];
            $record['translatedCount'] = 1;
            $record['untranslatedCount'] = 1;

            return $record;
        }

        /**
         * "from" uses "to": news use categories, tags and an author.
         *
         * @param array<int, array<string, mixed>> $news
         * @param array<int, array<string, mixed>> $categories
         * @param array<int, array<string, mixed>> $tags
         * @param array<int, array<string, mixed>> $authors
         */
        private function relate(array $news, array $categories, array $tags, array $authors): void
        {
            foreach ($news as $i => $record) {
                if ($categories !== []) {
                    // "Archive" (the last category) stays unused.
                    $this->links[] = [$record['cardId'], $categories[$i % (count($categories) - 1)]['cardId'], 'Categories'];
                    if ($i % 3 === 0) {
                        $this->links[] = [$record['cardId'], $categories[($i + 2) % (count($categories) - 1)]['cardId'], 'Categories'];
                    }
                }
                if ($tags !== [] && $i % 4 !== 3) {
                    $this->links[] = [$record['cardId'], $tags[$i % count($tags)]['cardId'], 'Tags'];
                    if ($i % 5 === 0) {
                        $this->links[] = [$record['cardId'], $tags[($i + 6) % count($tags)]['cardId'], 'Tags'];
                    }
                }
                if ($authors !== []) {
                    $this->links[] = [$record['cardId'], $authors[($i * 3) % (count($authors) - 2)]['cardId'], 'Author'];
                }
            }
        }

        /** A small image without a request: an SVG as a data URI. */
        private static function thumbnail(int $n): string
        {
            $hue = ($n * 47) % 360;
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48">'
                . '<rect width="48" height="48" fill="hsl(' . $hue . ' 45% 62%)"/>'
                . '<circle cx="' . (14 + $n % 20) . '" cy="16" r="7" fill="hsl(' . (($hue + 40) % 360) . ' 70% 85%)"/>'
                . '<path d="M0 40 L16 24 L28 34 L38 26 L48 36 V48 H0z" fill="hsl(' . $hue . ' 40% 38%)"/></svg>';

            return 'data:image/svg+xml,' . rawurlencode($svg);
        }
    }

    /**
     * @param array<string, mixed> $variables
     */
    function renderPage(array $variables, string $title): string
    {
        $view = new TemplateView();
        $context = $view->getRenderingContext();
        $context->setViewHelperResolver(new DemoViewHelperResolver());
        $paths = $context->getTemplatePaths();
        $paths->setTemplateRootPaths([ROOT . '/Resources/Private/Templates/']);
        $paths->setPartialRootPaths([ROOT . '/Resources/Private/Partials/']);
        $paths->setLayoutRootPaths([ROOT . '/Resources/Private/Layouts/']);
        $paths->setTemplatePathAndFilename(ROOT . '/Resources/Private/Templates/CanvasView.html');
        $context->getCache()?->flush();
        $view->assignMultiple($variables);
        // Fluid leaves a blank line for every tag of its own. They mean nothing in HTML and
        // would fill the committed pages with trailing whitespace.
        $content = trim((string)preg_replace(['/[ \t]+$/m', '/\n{2,}/'], ['', "\n"], (string)$view->render()));

        $labels = json_encode(Labels::forJavaScript(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $language = htmlspecialchars(Labels::$language);
        $pageTitle = htmlspecialchars($title);
        $base = BASE;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="{$language}">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$pageTitle}</title>
            <!-- Generated by render.php from Resources/Private/Templates/CanvasView.html. Do not edit by hand. -->
            <!-- The stylesheet of the TYPO3 backend (needs "composer install"); demo.css stands in for its tokens when it is missing. -->
            <link rel="stylesheet" href="demo.css">
            <link rel="stylesheet" href="{$base}vendor/typo3/cms-backend/Resources/Public/Css/backend.css">
            <link rel="stylesheet" href="{$base}Resources/Public/Css/base.css">
            <link rel="stylesheet" href="{$base}Resources/Public/Css/canvas-view.css">
            <link rel="stylesheet" href="demo-page.css">
            <script type="importmap">
            {
                "imports": {
                    "@webconsulting/records-list-types/": "{$base}Resources/Public/JavaScript/",
                    "@typo3/core/ajax/ajax-request.js": "./stubs/ajax-request.js",
                    "@typo3/backend/notification.js": "./stubs/notification.js",
                    "@typo3/backend/storage/client.js": "./stubs/client-storage.js",
                    "@typo3/backend/modal.js": "./stubs/modal.js",
                    "@typo3/backend/enum/severity.js": "./stubs/severity.js",
                    "@typo3/backend/ajax-data-handler.js": "./stubs/ajax-data-handler.js",
                    "@typo3/backend/context-menu-actions.js": "./stubs/context-menu-actions.js",
                    "@typo3/backend/security/sudo-mode-interceptor.js": "./stubs/sudo-mode-interceptor.js",
                    "@typo3/backend/icons.js": "./stubs/icons.js",
                    "@typo3/backend/viewport.js": "./stubs/viewport.js",
                    "lit-element": "./stubs/lit-element.js"
                }
            }
            </script>
            <script>
            // What the backend exports with PageRenderer::addInlineLanguageLabelFile() and its AJAX URL registry.
            window.TYPO3 = {
                lang: {$labels},
                settings: { ajaxUrls: { record_toggle_visibility: 'demo-api/toggle-visibility' } }
            };
            </script>
            <script type="module" src="./stubs/elements.js"></script>
            <script type="module" src="./demo.js"></script>
            <script type="module">
            import '@webconsulting/records-list-types/GridViewActions.js';
            import '@webconsulting/records-list-types/CanvasView.js';
            </script>
            </head>
            <body>
            <div class="module" data-module-name="records">
            <div class="module-docheader demo-docheader">
                <strong>{$pageTitle}</strong>
                <span class="demo-docheader__links">
                    <a href="index.html">All tables</a>
                    <a href="single.html">Single table</a>
                    <a href="empty.html">No records</a>
                    <button type="button" class="btn btn-default btn-sm" data-demo-action="scheme">Light / dark</button>
                </span>
            </div>
            <div class="module-body">
            <h1>Storage folder “Newsroom”</h1>
            {$content}
            <details class="demo-log">
                <summary>Requests to the stand-in for the server (<span data-demo-log-count>0</span>)</summary>
                <label><input type="checkbox" data-demo-action="fail-saves"> Let the next requests fail</label>
                <ol data-demo-log></ol>
            </details>
            </div>
            </div>
            </body>
            </html>

            HTML;
    }

    /**
     * @param list<string> $arguments
     */
    function main(array $arguments): int
    {
        $check = in_array('--check', $arguments, true);
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--language=')) {
                Labels::$language = substr($argument, 11);
            }
        }
        $suffix = Labels::$language === 'en' ? '' : '.' . Labels::$language;
        $pages = in_array('--perf', $arguments, true)
            ? ['perf' . $suffix . '.html' => [(new Fixture())->performance(), 'Canvas demo: 300 cards, 600 links']]
            : [
                'index' . $suffix . '.html' => [(new Fixture())->overview(), 'Canvas demo: all tables'],
                'single' . $suffix . '.html' => [(new Fixture())->singleTable(), 'Canvas demo: single table'],
                'empty' . $suffix . '.html' => [(new Fixture())->emptyPage(), 'Canvas demo: page without records'],
            ];

        $stale = 0;
        foreach ($pages as $file => [$variables, $title]) {
            $html = renderPage($variables, $title);
            $path = __DIR__ . '/' . $file;
            if ($check) {
                if (!is_file($path) || file_get_contents($path) !== $html) {
                    fwrite(STDERR, $file . " is out of date; run render.php\n");
                    $stale++;
                }
                continue;
            }
            file_put_contents($path, $html);
            fwrite(STDOUT, sprintf("%s  %d cards, %d links, %d KB\n", $file, substr_count($html, ' data-card-id='), count($variables['canvas']['config']['links']), (int)round(strlen($html) / 1024)));
        }

        return $stale > 0 ? 1 : 0;
    }

    exit(main(array_slice($argv, 1)));
}
