<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordTranslationGroupingService;

/**
 * Filters and translations: a record is listed when it, or one of its connected
 * translations in the selected permitted languages, satisfies the filter.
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

    #[Test]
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

    #[Test]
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
     * Uniform translation rule for the visibility filter: a record matches
     * when its default-language row or a selected connected translation
     * satisfies the filter.
     */
    #[Test]
    #[DataProvider('listAndCompact')]
    public function hiddenFilterLooksAtTheDefaultLanguageRecordOnly(string $viewMode): void
    {
        $this->seedContentWithMixedVisibility();
        $this->addTranslated('all-hidden', 'Hidden both', 'Beide versteckt', 1, 1);

        $hidden = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));
        $this->assertListedAndCounted(['all-hidden', 'hidden-default', 'hidden-translation'], $hidden, 'tt_content');
        self::assertContains($this->translations['hidden-default'], $hidden->translationUids('tt_content'));
        self::assertContains($this->translations['hidden-translation'], $hidden->translationUids('tt_content'));
        self::assertContains($this->translations['all-hidden'], $hidden->translationUids('tt_content'));

        $visible = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], self::BOTH_LANGUAGES));
        $this->assertListedAndCounted(['all-visible', 'hidden-default', 'hidden-translation'], $visible, 'tt_content');
        self::assertNotContains('all-hidden', $this->listed($visible, 'tt_content'));
        self::assertContains($this->translations['hidden-translation'], $visible->translationUids('tt_content'));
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

    #[Test]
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

    #[Test]
    #[DataProvider('viewModes')]
    public function workspaceFilterEvaluatesTranslationsChangedInsideTheWorkspace(string $viewMode): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->addTranslated('trans-to-match', 'Plain parent one', 'Plain german one');
        $this->addTranslated('trans-to-miss', 'Plain parent two', 'Needle live german');
        $this->addTranslated('both-versioned-to-match', 'Plain parent three', 'Plain german three');
        $this->addTranslated('both-versioned-to-miss', 'Plain parent four', 'Needle live german four');
        $this->addTranslated('other-ws-trans', 'Plain parent five', 'Plain german five');

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $this->translations['trans-to-match'], ['header' => 'Needle draft german']);
        $this->modifyRecord('tt_content', $this->translations['trans-to-miss'], ['header' => 'No longer matching german']);
        // Parents that also carry their own workspace version.
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'both-versioned-to-match'), ['header' => 'Edited parent three']);
        $this->modifyRecord('tt_content', $this->translations['both-versioned-to-match'], ['header' => 'Needle draft german three']);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'both-versioned-to-miss'), ['header' => 'Edited parent four']);
        $this->modifyRecord('tt_content', $this->translations['both-versioned-to-miss'], ['header' => 'Removed term german four']);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('tt_content', $this->translations['other-ws-trans'], ['header' => 'Needle only in other ws']);

        $this->switchWorkspace(self::WORKSPACE);
        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));

        $this->assertListedAndCounted(['both-versioned-to-match', 'trans-to-match'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function recursiveSearchKeepsConnectedTranslationsOnSubpages(string $viewMode): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->localizeRecord('pages', self::SUB_STORAGE, self::GERMAN);

        $rootParent = $this->add('tt_content', 'rootParent', [
            'header' => 'Recursive needle on root',
            'CType' => 'text',
        ], self::STORAGE);
        $rootGerman = $this->localizeRecord('tt_content', $rootParent, self::GERMAN);
        $this->modifyRecord('tt_content', $rootGerman, ['header' => 'Wurzel Deutsch']);

        $subParent = $this->add('tt_content', 'subParent', [
            'header' => 'Recursive needle on subpage',
            'CType' => 'text',
        ], self::SUB_STORAGE);
        $subGerman = $this->localizeRecord('tt_content', $subParent, self::GERMAN);
        $this->modifyRecord('tt_content', $subGerman, ['header' => 'Unterseite Deutsch']);

        $list = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
            'searchTerm' => 'Recursive needle',
            'search_levels' => '2',
        ] + self::BOTH_LANGUAGES);

        $this->assertListedAndCounted(['rootParent', 'subParent'], $list, 'tt_content');
        self::assertStringContainsString('Wurzel Deutsch', $list->html);
        self::assertStringContainsString('Unterseite Deutsch', $list->html);
        if ($viewMode === 'compact') {
            self::assertContains($rootGerman, $list->translationUids('tt_content'));
            self::assertContains($subGerman, $list->translationUids('tt_content'));
        }
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function workspaceMovedParentKeepsItsConnectedTranslation(string $viewMode): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->localizeRecord('pages', self::SUB_STORAGE, self::GERMAN);

        $parent = $this->add('tt_content', 'movedParent', [
            'header' => 'Moved needle item',
            'CType' => 'text',
        ], self::STORAGE);
        $german = $this->localizeRecord('tt_content', $parent, self::GERMAN);
        $this->modifyRecord('tt_content', $german, ['header' => 'Verschobene Uebersetzung']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->moveRecord('tt_content', $parent, self::SUB_STORAGE);

        // Recursive search from STORAGE finds the moved parent on SUB_STORAGE
        // under its move-pointer row; its connected translation must stay attached.
        $recursive = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
            'searchTerm' => 'Moved needle',
            'search_levels' => '2',
        ] + self::BOTH_LANGUAGES);
        $this->assertListedAndCounted(['movedParent'], $recursive, 'tt_content');
        self::assertStringContainsString('Verschobene Uebersetzung', $recursive->html);

        // Direct listing on SUB_STORAGE also attaches the moved translation.
        $direct = $this->renderList(self::SUB_STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
        ] + self::BOTH_LANGUAGES);
        $this->assertListedAndCounted(['movedParent'], $direct, 'tt_content');
        self::assertStringContainsString('Verschobene Uebersetzung', $direct->html);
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
