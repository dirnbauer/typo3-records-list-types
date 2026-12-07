<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

/**
 * Read-only view on the HTML of a rendered Records module.
 *
 * It understands the markup of the classic List View (core) and of the Grid,
 * Compact and Teaser views, so the same assertions run against every view.
 */
final readonly class RenderedRecordList
{
    private \Dom\HTMLDocument $document;

    public function __construct(
        public string $html,
    ) {
        $this->document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /**
     * Uids of the records listed for a table, in display order. Translation
     * rows nested below a record are not part of the result.
     *
     * @return list<int>
     */
    public function uids(string $table): array
    {
        $selectors = [
            // Classic List View
            'tr.t3js-entity[data-table="' . $table . '"][data-l10nparent="0"]',
            // Compact view
            'tr.compactview-row[data-table="' . $table . '"][data-uid]:not(.compactview-row--translation)',
            // Grid view
            '.gridview-card-grid[data-table="' . $table . '"] .gridview-card-wrapper[data-uid]',
            // Teaser view
            'article.teaserview-card[data-table="' . $table . '"][data-uid]',
        ];

        $uids = [];
        foreach ($selectors as $selector) {
            foreach ($this->document->querySelectorAll($selector) as $element) {
                $uid = $element->getAttribute('data-uid');
                if (is_numeric($uid)) {
                    $uids[] = (int)$uid;
                }
            }
        }

        return $uids;
    }

    /**
     * Uids of translation rows rendered below their default-language record.
     *
     * @return list<int>
     */
    public function translationUids(string $table): array
    {
        $uids = [];
        // Classic List View: translations are entity rows that point to their parent.
        foreach ($this->document->querySelectorAll('tr.t3js-entity[data-table="' . $table . '"]') as $element) {
            $parent = $element->getAttribute('data-l10nparent');
            $uid = $element->getAttribute('data-uid');
            if (is_numeric($parent) && (int)$parent > 0 && is_numeric($uid)) {
                $uids[] = (int)$uid;
            }
        }
        // Compact view: the uid of an existing translation is printed in the uid cell.
        foreach ($this->document->querySelectorAll('tr.compactview-row--translation-translated[data-table="' . $table . '"] .compactview-row__uid') as $element) {
            $uid = trim($element->textContent ?? '');
            if (is_numeric($uid)) {
                $uids[] = (int)$uid;
            }
        }

        return $uids;
    }

    public function hasTable(string $table): bool
    {
        return $this->document->querySelector('#t3-table-' . $table) !== null;
    }

    /**
     * The record count printed in the table heading, e.g. "Page Content (3)".
     */
    public function headingCount(string $table): ?int
    {
        $element = $this->document->querySelector('#t3-table-' . $table . ' .recordlist-heading-title span');
        if ($element === null) {
            return null;
        }
        $text = trim($element->textContent ?? '');

        return is_numeric($text) ? (int)$text : null;
    }

    /**
     * Text of the "nothing to show" panel of the alternative views.
     */
    public function emptyMessage(): ?string
    {
        $element = $this->document->querySelector('.recordlist-empty__message');

        return $element === null ? null : trim($element->textContent ?? '');
    }

    public function emptyResetUrl(): ?string
    {
        $element = $this->document->querySelector('.recordlist-empty a[href]');

        return $element?->getAttribute('href');
    }

    public function hasFilterPanel(): bool
    {
        return $this->document->querySelector('section.recordlist-filters-block') !== null;
    }

    /**
     * Warning callouts rendered inside the filter panel.
     *
     * @return list<string>
     */
    public function filterWarnings(): array
    {
        $warnings = [];
        foreach ($this->document->querySelectorAll('.recordlist-filters__warning') as $element) {
            $text = trim((string)preg_replace('/\s+/', ' ', $element->textContent ?? ''));
            if ($text !== '') {
                $warnings[] = $text;
            }
        }

        return $warnings;
    }

    /**
     * Decoded payload of the active-filter state marker exposed for browser
     * scripts (download forwarding), or null when no filter is active.
     *
     * @return array{table: string, values: array<string, mixed>}|null
     */
    public function activeFiltersState(): ?array
    {
        $element = $this->document->querySelector('[data-recordlist-active-filters]');
        if ($element === null) {
            return null;
        }
        $raw = $element->getAttribute('data-recordlist-active-filters');
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['table'] ?? null) || !is_array($decoded['values'] ?? null)) {
            return null;
        }

        $values = [];
        foreach ($decoded['values'] as $key => $value) {
            $values[(string)$key] = $value;
        }

        return [
            'table' => $decoded['table'],
            'values' => $values,
        ];
    }

    /**
     * Filter ids offered by the filter panel, in display order.
     *
     * @return list<string>
     */
    public function filterIds(string $table): array
    {
        $ids = [];
        $prefix = 'recordFilters[' . $table . '][';
        foreach ($this->document->querySelectorAll('form.recordlist-filters [name]') as $element) {
            $name = (string)$element->getAttribute('name');
            if (!str_starts_with($name, $prefix)) {
                continue;
            }
            $id = substr($name, strlen($prefix));
            $end = strpos($id, ']');
            $ids[] = $end === false ? $id : substr($id, 0, $end);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Options of a select, boolean or category filter as value => label.
     *
     * @return array<string, string>
     */
    public function filterOptions(string $table, string $filterId): array
    {
        $name = 'recordFilters[' . $table . '][' . $filterId . ']';
        $options = [];
        foreach ($this->document->querySelectorAll('form.recordlist-filters select[name="' . $name . '"] option') as $option) {
            $options[(string)$option->getAttribute('value')] = trim($option->textContent ?? '');
        }
        foreach ($this->document->querySelectorAll('form.recordlist-filters input[type="radio"][name="' . $name . '"]') as $input) {
            $label = $input->closest('label');
            $options[(string)$input->getAttribute('value')] = $label === null
                ? ''
                : trim((string)preg_replace('/\s+/', ' ', $label->textContent ?? ''));
        }

        return $options;
    }

    /**
     * Hidden fields of the filter form as name => value.
     *
     * @return array<string, string>
     */
    public function filterFormHiddenFields(): array
    {
        $fields = [];
        foreach ($this->document->querySelectorAll('form.recordlist-filters input[type="hidden"]') as $input) {
            $fields[(string)$input->getAttribute('name')] = (string)$input->getAttribute('value');
        }

        return $fields;
    }

    public function filterFormAction(): ?string
    {
        return $this->document->querySelector('form.recordlist-filters')?->getAttribute('action');
    }

    /**
     * Target of the search box form.
     */
    public function searchFormAction(): ?string
    {
        return $this->document->querySelector('input[name="searchTerm"]:not([type="hidden"])')?->closest('form')?->getAttribute('action');
    }

    /**
     * The "returnUrl" of every record edit link of a table, i.e. where the
     * editor lands after closing the edit form.
     *
     * @return list<string>
     */
    public function editReturnUrls(string $table): array
    {
        $editUrls = array_merge(
            // Alternative views
            $this->attributeValues('typo3-backend-contextual-record-edit-trigger[edit-url]', 'edit-url'),
            // Classic List View
            $this->hrefs('tr.t3js-entity[data-table="' . $table . '"] a[href*="/record/edit"]'),
        );
        $returnUrls = [];
        foreach ($editUrls as $editUrl) {
            $query = self::queryOf($editUrl);
            $edit = $query['edit'] ?? null;
            if (!is_array($edit) || !isset($edit[$table]) || !is_string($query['returnUrl'] ?? null)) {
                continue;
            }
            $returnUrls[] = $query['returnUrl'];
        }

        return $returnUrls;
    }

    /**
     * All link targets below the elements matching a CSS selector.
     *
     * @return list<string>
     */
    public function hrefs(string $selector): array
    {
        $hrefs = [];
        foreach ($this->document->querySelectorAll($selector) as $element) {
            $href = $element->getAttribute('href');
            if ($href !== null && $href !== '') {
                $hrefs[] = $href;
            }
        }

        return $hrefs;
    }

    /**
     * @return list<string>
     */
    public function attributeValues(string $selector, string $attribute): array
    {
        $values = [];
        foreach ($this->document->querySelectorAll($selector) as $element) {
            $value = $element->getAttribute($attribute);
            if ($value !== null && $value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    public function text(string $selector): ?string
    {
        $element = $this->document->querySelector($selector);

        return $element === null ? null : trim((string)preg_replace('/\s+/', ' ', $element->textContent ?? ''));
    }

    public function count(string $selector): int
    {
        return $this->document->querySelectorAll($selector)->length;
    }

    /**
     * Query parameters of a URL found in the rendered page.
     *
     * @return array<string, mixed>
     */
    public static function queryOf(string $url): array
    {
        $query = parse_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5), PHP_URL_QUERY);
        if (!is_string($query)) {
            return [];
        }
        parse_str($query, $parsed);
        $params = [];
        foreach ($parsed as $key => $value) {
            $params[(string)$key] = $value;
        }

        return $params;
    }
}
