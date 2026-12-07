<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordTranslationGroupingService;

/**
 * H7: filters and translations.
 *
 * With a language selected, core's record-list query returns default-language
 * records and free-mode translations (l10n_parent = 0); connected
 * translations are rendered nested below their parent. The filters are added
 * to that query, so they only ever look at the rows it returns.
 *
 * The page is translated to German and both languages are selected. Content:
 *
 *   label              English header         German header
 *   both               Needle both            Needle beides
 *   translation-only   Plain original         Needle nur deutsch
 *   default-only       Needle default only    Anders
 *   untranslated       Needle untranslated    -
 *   free               -                      Needle free (free mode)
 *   miss               Plain                  Schlicht
 */
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordTranslationGroupingService::class)]
#[CoversClass(RecordListController::class)]
final class TranslationFilterTest extends AbstractRecordFilterTestCase
{
    private const array BOTH_LANGUAGES = ['languages' => ['0', '1']];

    /** @var array<string, int> */
    private array $translations = [];

    /**
     * @return iterable<string, array{string}>
     */
    public static function listAndCompact(): iterable
    {
        yield 'list' => ['list'];
        yield 'compact' => ['compact'];
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function textFilterListsMatchingDefaultLanguageAndFreeModeRecordsOnce(string $viewMode): void
    {
        $this->seedTranslatedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));

        $listed = $this->listed($list, 'tt_content');
        foreach (['both', 'default-only', 'untranslated', 'free'] as $label) {
            self::assertContains($label, $listed);
        }
        self::assertNotContains('miss', $listed);
        self::assertSame(array_values(array_unique($listed)), $listed, 'No record is listed twice.');
        self::assertSame(count($listed), $list->headingCount('tt_content'), 'The heading count agrees with the listed rows.');
    }

    #[Test]
    #[DataProvider('listAndCompact')]
    public function translationsOfAListedRecordAreShownNestedEvenWhenTheyDoNotMatch(string $viewMode): void
    {
        $this->seedTranslatedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));

        $nested = $list->translationUids('tt_content');
        self::assertContains($this->translations['both'], $nested);
        self::assertContains($this->translations['default-only'], $nested, 'The German "Anders" stays visible below its matching parent.');
        self::assertNotContains($this->translations['miss'], $nested);
        self::assertNotContains($this->uid('tt_content', 'free'), $nested, 'A free-mode translation is a row of its own, not a nested one.');
    }

    /**
     * H7, confirmed. The text filter is one more AND condition on the rows of
     * the default-language query (Classes/Service/RecordFilterQueryService.php:213-234).
     * A record whose only match is in a connected translation is not part of
     * that query result, so neither the record nor the matching translation is
     * shown. Core closed the same gap for its search box with
     * DatabaseRecordList::makeTranslationSearchConstraint(); see
     * coreSearchFindsARecordThroughItsTranslation().
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function textFilterFindsARecordWhoseTranslationMatches(string $viewMode): void
    {
        $this->seedTranslatedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));

        self::assertContains(
            'translation-only',
            $this->listed($list, 'tt_content'),
            'The German header "Needle nur deutsch" matches, but its record is not listed.',
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function coreSearchFindsARecordThroughItsTranslation(string $viewMode): void
    {
        $this->seedTranslatedContent();

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'needle'] + self::BOTH_LANGUAGES);

        $this->assertListedAndCounted(['both', 'translation-only', 'default-only', 'untranslated', 'free'], $list, 'tt_content');
    }

    /**
     * H7, confirmed for the visibility filter: "Hidden" lists the hidden
     * default-language records only. A hidden German translation of a visible
     * record satisfies the filter but is not shown.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('listAndCompact')]
    public function hiddenFilterFindsAHiddenTranslationOfAVisibleRecord(string $viewMode): void
    {
        $this->seedContentWithMixedVisibility();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));

        self::assertContains(
            $this->translations['hidden-translation'],
            $list->translationUids('tt_content'),
            'The hidden German translation is not on the page; listed records: ' . implode(', ', $this->listed($list, 'tt_content')),
        );
    }

    /**
     * What the visibility filter does today, in both directions.
     */
    #[Test]
    #[DataProvider('listAndCompact')]
    public function hiddenFilterLooksAtTheDefaultLanguageRecordOnly(string $viewMode): void
    {
        $this->seedContentWithMixedVisibility();

        $hidden = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));
        $this->assertListedAndCounted(['hidden-default'], $hidden, 'tt_content');
        self::assertSame(
            [$this->translations['hidden-default']],
            $hidden->translationUids('tt_content'),
            'The visible German translation of the hidden record is shown nested in the "Hidden" list.',
        );

        $visible = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], self::BOTH_LANGUAGES));
        $this->assertListedAndCounted(['hidden-translation', 'all-visible'], $visible, 'tt_content');
        self::assertContains(
            $this->translations['hidden-translation'],
            $visible->translationUids('tt_content'),
            'The hidden German translation of the visible record is shown nested in the "Visible" list.',
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function freeModeTranslationIsFilteredByItsOwnValues(string $viewMode): void
    {
        $this->seedTranslatedContent();
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'free'), ['hidden' => 1]);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));

        $this->assertListedAndCounted(['free'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function withOnlyTheDefaultLanguageSelectedNoTranslationIsListed(string $viewMode): void
    {
        $this->seedTranslatedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], ['languages' => ['0']]));

        $this->assertListedAndCounted(['both', 'default-only', 'untranslated'], $list, 'tt_content');
        self::assertSame([], $list->translationUids('tt_content'));
    }

    /**
     * New finding, not specific to filters but visible with them. For "pages"
     * core's query also returns the translations of the subpages when their
     * language is selected (DatabaseRecordList::getQueryBuilder() adds
     * l10n_parent = 0 only for other tables). The alternative views count
     * these rows, but RecordTranslationGroupingService drops every row that is
     * a connected translation (Classes/Service/RecordTranslationGroupingService.php:54-62),
     * so the heading and the pagination count rows that are never shown.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('alternativeViewModes')]
    public function pagesListCountsExactlyTheRowsItShowsWhenSubpagesAreTranslated(string $viewMode): void
    {
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);
        $translated = $this->add('pages', 'translated', ['title' => 'Needle page', 'doktype' => 1, 'hidden' => 0], self::SECOND_STORAGE);
        $this->add('pages', 'untranslated', ['title' => 'Needle page without translation', 'doktype' => 1, 'hidden' => 0], self::SECOND_STORAGE);
        $german = $this->localizeRecord('pages', $translated, self::GERMAN);
        $this->modifyRecord('pages', $german, ['title' => 'Needle Seite']);

        $list = $this->renderList(self::SECOND_STORAGE, self::listQuery('pages', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));

        self::assertSame(
            count($list->uids('pages')),
            $list->headingCount('pages'),
            'Rows shown: ' . implode(', ', $this->listed($list, 'pages')) . '. The heading must count the same rows.',
        );
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function seedTranslatedContent(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->addTranslated('both', 'Needle both', 'Needle beides');
        $this->addTranslated('translation-only', 'Plain original', 'Needle nur deutsch');
        $this->addTranslated('default-only', 'Needle default only', 'Anders');
        $this->addTranslated('miss', 'Plain', 'Schlicht');
        $this->add('tt_content', 'untranslated', ['header' => 'Needle untranslated', 'CType' => 'text']);
        $this->add('tt_content', 'free', ['header' => 'Needle free', 'CType' => 'text', 'sys_language_uid' => self::GERMAN]);

        $free = $this->rawRows('tt_content', 'uid = ' . $this->uid('tt_content', 'free'))[0];
        self::assertSame([self::GERMAN, 0], [(int)$free['sys_language_uid'], (int)$free['l18n_parent']], 'Fixture check: "free" is a free-mode German record.');
    }

    private function seedContentWithMixedVisibility(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->addTranslated('hidden-translation', 'Visible original', 'Versteckte Übersetzung', 0, 1);
        $this->addTranslated('hidden-default', 'Hidden original', 'Sichtbare Übersetzung', 1, 0);
        $this->addTranslated('all-visible', 'Visible both', 'Beide sichtbar', 0, 0);
    }

    private function addTranslated(string $label, string $header, string $germanHeader, int $hidden = 0, int $germanHidden = 0): void
    {
        $uid = $this->add('tt_content', $label, ['header' => $header, 'CType' => 'text', 'hidden' => $hidden]);
        $translation = $this->localizeRecord('tt_content', $uid, self::GERMAN);
        $this->modifyRecord('tt_content', $translation, ['header' => $germanHeader, 'hidden' => $germanHidden]);
        $this->translations[$label] = $translation;

        $row = $this->rawRows('tt_content', 'uid = ' . $translation)[0];
        self::assertSame(
            [self::GERMAN, $uid, $germanHeader, $germanHidden],
            [(int)$row['sys_language_uid'], (int)$row['l18n_parent'], $row['header'], (int)$row['hidden']],
            'Fixture check: the German translation of "' . $label . '" is connected and stored as intended.',
        );
    }
}
