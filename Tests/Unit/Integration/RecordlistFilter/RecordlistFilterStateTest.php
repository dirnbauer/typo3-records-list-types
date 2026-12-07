<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Integration\RecordlistFilter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterState;

#[CoversClass(RecordlistFilterState::class)]
final class RecordlistFilterStateTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER']);
        parent::tearDown();
    }

    #[Test]
    public function returnsEmptyStateWithoutBackendUserOrSavedFilters(): void
    {
        unset($GLOBALS['BE_USER']);
        $state = new RecordlistFilterState();

        self::assertFalse($state->hasSavedFilter('tt_content'));
        self::assertFalse($state->hasSavedOverviewFilter('tt_content'));
        self::assertSame([], $state->getTablesWithSavedOverviewFilters());
        self::assertFalse($state->hasEffectiveSavedFilterForRequest('tt_content'));
        self::assertFalse($state->hasEffectiveSavedFilterForRequest(''));

        $userWithMalformedUc = $this->createBackendUser('not-an-array');
        self::assertFalse($state->hasSavedFilter('tt_content', $userWithMalformedUc));
        self::assertSame([], $state->getTablesWithSavedOverviewFilters($userWithMalformedUc));
    }

    #[Test]
    public function distinguishesSavedRulesEmptyRulesAndOverviewFlag(): void
    {
        $user = $this->createBackendUser([
            'tt_content' => [
                'condition' => 'AND',
                'overview' => true,
                'rules' => [
                    ['field' => 'header', 'operator' => 'contains', 'value' => 'Alpha'],
                ],
            ],
            'pages' => [
                'condition' => 'AND',
                'overview' => false,
                'rules' => [
                    ['field' => 'title', 'operator' => 'contains', 'value' => 'Home'],
                ],
            ],
            'fe_users' => [
                'condition' => 'AND',
                'overview' => true,
                'rules' => [],
            ],
            'sys_category' => 'corrupted',
        ]);

        $state = new RecordlistFilterState();

        self::assertTrue($state->hasSavedFilter('tt_content', $user));
        self::assertTrue($state->hasSavedOverviewFilter('tt_content', $user));

        self::assertTrue($state->hasSavedFilter('pages', $user));
        self::assertFalse($state->hasSavedOverviewFilter('pages', $user));

        self::assertFalse($state->hasSavedFilter('fe_users', $user));
        self::assertFalse($state->hasSavedOverviewFilter('fe_users', $user));

        self::assertFalse($state->hasSavedFilter('sys_category', $user));
        self::assertFalse($state->hasSavedFilter('', $user));

        self::assertSame(['tt_content'], $state->getTablesWithSavedOverviewFilters($user));
        self::assertTrue($state->hasEffectiveSavedFilterForRequest('pages', $user));
        self::assertFalse($state->hasEffectiveSavedFilterForRequest('fe_users', $user));
        self::assertTrue($state->hasEffectiveSavedFilterForRequest('', $user));
    }

    #[Test]
    public function allTablesEffectiveCheckIsFalseWhenNoSavedFilterHasOverviewFlag(): void
    {
        $user = $this->createBackendUser([
            'tt_content' => [
                'condition' => 'AND',
                'overview' => false,
                'rules' => [
                    ['field' => 'header', 'operator' => 'contains', 'value' => 'Alpha'],
                ],
            ],
        ]);
        $GLOBALS['BE_USER'] = $user;

        $state = new RecordlistFilterState();

        self::assertTrue($state->hasEffectiveSavedFilterForRequest('tt_content'));
        self::assertFalse($state->hasEffectiveSavedFilterForRequest(''));
    }

    private function createBackendUser(mixed $recordlistFilterConfig): BackendUserAuthentication
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->uc = ['recordlist_filter' => $recordlistFilterConfig];

        return $user;
    }
}
