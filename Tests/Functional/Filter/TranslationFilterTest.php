<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordTranslationGroupingService;

/**
 * Filters and translations: a record is listed when it, or one of its connected
 * translations in the selected permitted languages, satisfies the filter;
 * free-mode translations are filtered as standalone rows.
 */
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordTranslationGroupingService::class)]
#[CoversClass(RecordListController::class)]
final class TranslationFilterTest extends AbstractRecordFilterTestCase
{
    private const array BOTH_LANGUAGES = ['languages' => ['0', '1']];

    /** @var array<string, int> */
    private array $translations = [];

    #[Test]
    public function textFilterAndSearchMatchParentsTranslationsAndFreeModeRespectingLanguageSelection(): void
    {
        $this->seedTranslatedContent();

        foreach (['list', 'compact'] as $viewMode) {
            // 1. Text filter matches default, translation-only, both, untranslated, and free-mode once.
            $filtered = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));
            $this->assertListedAndCounted(['both', 'translation-only', 'default-only', 'untranslated', 'free'], $filtered, 'tt_content', $viewMode);

            // Connected translations stay nested below matching parents even if the translation itself didn't match.
            $nested = $filtered->translationUids('tt_content');
            self::assertContains($this->translations['both'], $nested);
            self::assertContains($this->translations['default-only'], $nested);
            self::assertNotContains($this->translations['miss'], $nested);
            self::assertNotContains($this->uid('tt_content', 'free'), $nested);

            // 2. Core search finds records through connected translations too.
            $searched = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'needle'] + self::BOTH_LANGUAGES);
            $this->assertListedAndCounted(['both', 'translation-only', 'default-only', 'untranslated', 'free'], $searched, 'tt_content', $viewMode);

            // 3. With only default language selected, translation-only & free-mode records are excluded.
            $defaultOnly = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], ['languages' => ['0']]));
            $this->assertListedAndCounted(['both', 'default-only', 'untranslated'], $defaultOnly, 'tt_content', $viewMode);
            self::assertSame([], $defaultOnly->translationUids('tt_content'));
        }

        // 4. Free-mode translation is filtered by its own hidden flag.
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'free'), ['hidden' => 1]);
        foreach (['list', 'compact'] as $viewMode) {
            $hiddenFree = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));
            $this->assertListedAndCounted(['free'], $hiddenFree, 'tt_content', $viewMode);
        }
    }

    #[Test]
    public function visibilityFilterMatchesDefaultOrSelectedConnectedTranslation(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->addTranslated('hidden-translation', 'Visible original', 'Versteckte Übersetzung', 0, 1);
        $this->addTranslated('hidden-default', 'Hidden original', 'Sichtbare Übersetzung', 1, 0);
        $this->addTranslated('all-visible', 'Visible both', 'Beide sichtbar', 0, 0);
        $this->addTranslated('all-hidden', 'Hidden both', 'Beide versteckt', 1, 1);

        foreach (['list', 'compact'] as $viewMode) {
            $hidden = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], self::BOTH_LANGUAGES));
            $this->assertListedAndCounted(['all-hidden', 'hidden-default', 'hidden-translation'], $hidden, 'tt_content', $viewMode);
            self::assertContains($this->translations['hidden-default'], $hidden->translationUids('tt_content'));
            self::assertContains($this->translations['hidden-translation'], $hidden->translationUids('tt_content'));
            self::assertContains($this->translations['all-hidden'], $hidden->translationUids('tt_content'));

            $visible = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], self::BOTH_LANGUAGES));
            $this->assertListedAndCounted(['all-visible', 'hidden-default', 'hidden-translation'], $visible, 'tt_content', $viewMode);
            self::assertNotContains('all-hidden', $this->listed($visible, 'tt_content'));
            self::assertContains($this->translations['hidden-translation'], $visible->translationUids('tt_content'));
        }
    }

    #[Test]
    public function pagesListCountsExactlyTheRowsItShowsWhenSubpagesAreTranslated(): void
    {
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);
        $translated = $this->add('pages', 'translated', ['title' => 'Needle page', 'doktype' => 1, 'hidden' => 0], self::SECOND_STORAGE);
        $this->add('pages', 'untranslated', ['title' => 'Needle page without translation', 'doktype' => 1, 'hidden' => 0], self::SECOND_STORAGE);
        $german = $this->localizeRecord('pages', $translated, self::GERMAN);
        $this->modifyRecord('pages', $german, ['title' => 'Needle Seite']);

        foreach (['grid', 'compact'] as $viewMode) {
            $list = $this->renderList(self::SECOND_STORAGE, self::listQuery('pages', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));
            self::assertSame(count($list->uids('pages')), $list->headingCount('pages'), $viewMode);
        }
    }

    #[Test]
    public function workspaceFilterEvaluatesTranslationsChangedInsideTheWorkspace(): void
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
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'both-versioned-to-match'), ['header' => 'Edited parent three']);
        $this->modifyRecord('tt_content', $this->translations['both-versioned-to-match'], ['header' => 'Needle draft german three']);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'both-versioned-to-miss'), ['header' => 'Edited parent four']);
        $this->modifyRecord('tt_content', $this->translations['both-versioned-to-miss'], ['header' => 'Removed term german four']);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('tt_content', $this->translations['other-ws-trans'], ['header' => 'Needle only in other ws']);

        $this->switchWorkspace(self::WORKSPACE);
        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], self::BOTH_LANGUAGES));
            $this->assertListedAndCounted(['both-versioned-to-match', 'trans-to-match'], $list, 'tt_content', $viewMode);
        }
    }

    #[Test]
    public function recursiveSearchAndWorkspaceMovedParentKeepConnectedTranslations(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->localizeRecord('pages', self::SUB_STORAGE, self::GERMAN);

        $rootParent = $this->add('tt_content', 'rootParent', ['header' => 'Recursive needle on root', 'CType' => 'text'], self::STORAGE);
        $rootGerman = $this->localizeRecord('tt_content', $rootParent, self::GERMAN);
        $this->modifyRecord('tt_content', $rootGerman, ['header' => 'Wurzel Deutsch']);

        $subParent = $this->add('tt_content', 'subParent', ['header' => 'Recursive needle on subpage', 'CType' => 'text'], self::SUB_STORAGE);
        $subGerman = $this->localizeRecord('tt_content', $subParent, self::GERMAN);
        $this->modifyRecord('tt_content', $subGerman, ['header' => 'Unterseite Deutsch']);

        $recursive = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => 'compact',
            'searchTerm' => 'Recursive needle',
            'search_levels' => '2',
        ] + self::BOTH_LANGUAGES);
        $this->assertListedAndCounted(['rootParent', 'subParent'], $recursive, 'tt_content');
        self::assertContains($rootGerman, $recursive->translationUids('tt_content'));
        self::assertContains($subGerman, $recursive->translationUids('tt_content'));

        // Move rootParent to SUB_STORAGE inside workspace: both recursive search and direct list keep its translation.
        $this->switchWorkspace(self::WORKSPACE);
        $this->moveRecord('tt_content', $rootParent, self::SUB_STORAGE);

        $movedRecursive = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => 'compact',
            'searchTerm' => 'Recursive needle on root',
            'search_levels' => '2',
        ] + self::BOTH_LANGUAGES);
        $this->assertListedAndCounted(['rootParent'], $movedRecursive, 'tt_content');
        self::assertStringContainsString('Wurzel Deutsch', $movedRecursive->html);

        $movedDirect = $this->renderList(self::SUB_STORAGE, [
            'table' => 'tt_content',
            'displayMode' => 'compact',
        ] + self::BOTH_LANGUAGES);
        $this->assertListedAndCounted(['rootParent', 'subParent'], $movedDirect, 'tt_content');
        self::assertStringContainsString('Wurzel Deutsch', $movedDirect->html);
    }

    private function seedTranslatedContent(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->addTranslated('both', 'Needle both', 'Needle beides');
        $this->addTranslated('translation-only', 'Plain original', 'Needle nur deutsch');
        $this->addTranslated('default-only', 'Needle default only', 'Anders');
        $this->addTranslated('miss', 'Plain', 'Schlicht');
        $this->add('tt_content', 'untranslated', ['header' => 'Needle untranslated', 'CType' => 'text']);
        $this->add('tt_content', 'free', ['header' => 'Needle free', 'CType' => 'text', 'sys_language_uid' => self::GERMAN]);
    }

    private function addTranslated(string $label, string $header, string $germanHeader, int $hidden = 0, int $germanHidden = 0): void
    {
        $uid = $this->add('tt_content', $label, ['header' => $header, 'CType' => 'text', 'hidden' => $hidden]);
        $translation = $this->localizeRecord('tt_content', $uid, self::GERMAN);
        $this->modifyRecord('tt_content', $translation, ['header' => $germanHeader, 'hidden' => $germanHidden]);
        $this->translations[$label] = $translation;
    }
}
