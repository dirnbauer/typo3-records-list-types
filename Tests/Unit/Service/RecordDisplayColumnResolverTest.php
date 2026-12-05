<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\RecordDisplayColumnResolver;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class RecordDisplayColumnResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TCA']['tx_demo'] = [
            'ctrl' => [
                'label' => 'title',
                'crdate' => 'crdate',
                'searchFields' => 'title,abstract,bodytext',
            ],
            'columns' => [
                'title' => ['label' => 'Title', 'config' => ['type' => 'input']],
                'date' => ['label' => 'Date', 'exclude' => true, 'config' => ['type' => 'datetime']],
                'starttime' => ['label' => 'Start', 'exclude' => true, 'config' => ['type' => 'datetime']],
                'abstract' => ['label' => 'Abstract', 'exclude' => true, 'config' => ['type' => 'text']],
                'description' => ['label' => 'Description', 'exclude' => true, 'config' => ['type' => 'text']],
                'bodytext' => ['label' => 'Bodytext', 'config' => ['type' => 'text']],
                'internal_data' => ['label' => 'Internal', 'config' => ['type' => 'passthrough']],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER'], $GLOBALS['TCA']['tx_demo']);
        parent::tearDown();
    }

    #[Test]
    public function teaserAndDatetimePickFirstReadableCandidate(): void
    {
        $GLOBALS['BE_USER'] = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        $subject = $this->createSubject();

        self::assertSame(
            ['title', 'crdate', 'bodytext'],
            array_column($subject->getSpecificDisplayColumns('tx_demo', ['label', 'datetime', 'teaser']), 'field'),
        );
        self::assertSame(
            ['title', 'crdate', 'bodytext'],
            array_column($subject->getTeaserDisplayColumns('tx_demo'), 'field'),
        );

        $GLOBALS['BE_USER'] = $this->createEditor(
            tablesSelect: ['tx_demo'],
            nonExcludeFields: ['tx_demo:starttime', 'tx_demo:description'],
        );

        self::assertSame(
            ['title', 'starttime', 'description'],
            array_column($subject->getSpecificDisplayColumns('tx_demo', ['label', 'datetime', 'teaser']), 'field'),
        );
        self::assertSame(
            ['title', 'starttime', 'description'],
            array_column($subject->getTeaserDisplayColumns('tx_demo'), 'field'),
        );
    }

    #[Test]
    public function configuredDescriptionFieldIsTheTeaserColumnOnlyWhenItExistsAndIsReadable(): void
    {
        $teaserColumns = fn(string $descriptionField): array => [
            array_column($this->createSubject()->getSpecificDisplayColumns('tx_demo', ['teaser'], $descriptionField), 'field'),
            array_slice(array_column($this->createSubject()->getTeaserDisplayColumns('tx_demo', $descriptionField), 'field'), 2),
        ];

        $GLOBALS['BE_USER'] = $this->createEditor(
            tablesSelect: ['tx_demo'],
            nonExcludeFields: ['tx_demo:abstract', 'tx_demo:description'],
        );
        self::assertSame([['bodytext'], ['bodytext']], $teaserColumns('bodytext'));
        self::assertSame([['description'], ['description']], $teaserColumns(' description '));
        self::assertSame([['abstract'], ['abstract']], $teaserColumns('no_such_field'));
        self::assertSame([['abstract'], ['abstract']], $teaserColumns('internal_data'));

        // An exclude field the editor has no access to must not come back through the configuration.
        $GLOBALS['BE_USER'] = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        self::assertSame([['bodytext'], ['bodytext']], $teaserColumns('description'));
    }

    #[Test]
    public function explicitDisplayColumnsAndTcaColumnsRespectPermissions(): void
    {
        $GLOBALS['BE_USER'] = $this->createEditor(
            tablesSelect: ['tx_demo'],
            nonExcludeFields: [],
            displayFields: ['tx_demo' => ['title', 'abstract', 'bodytext', 'internal_data']],
        );
        $subject = $this->createSubject();

        self::assertSame(
            ['title', 'bodytext'],
            array_column($subject->getDisplayColumns('tx_demo', []), 'field'),
        );
        self::assertSame(
            ['title', 'bodytext'],
            array_column($subject->getSpecificDisplayColumns('tx_demo', ['label', 'abstract', 'bodytext', 'internal_data']), 'field'),
        );
    }

    #[Test]
    public function returnsNoColumnsWithoutTableReadAccess(): void
    {
        $GLOBALS['BE_USER'] = $this->createEditor(tablesSelect: [], nonExcludeFields: []);
        $subject = $this->createSubject();

        self::assertSame([], $subject->getDisplayColumns('tx_demo', []));
        self::assertSame([], $subject->getSpecificDisplayColumns('tx_demo', ['label', 'datetime', 'teaser']));
        self::assertSame([], $subject->getTeaserDisplayColumns('tx_demo'));
    }

    private function createSubject(): RecordDisplayColumnResolver
    {
        $tcaConfigService = new TcaTableConfigurationService();
        $schemaFactory = self::createStub(TcaSchemaFactory::class);
        $schemaFactory->method('has')->willReturn(false);

        return new RecordDisplayColumnResolver(
            $tcaConfigService,
            new RecordFieldPermissionService($schemaFactory, $tcaConfigService),
        );
    }

    /**
     * @param list<string> $tablesSelect
     * @param list<string> $nonExcludeFields
     * @param array<string, list<string>> $displayFields
     */
    private function createEditor(array $tablesSelect, array $nonExcludeFields, array $displayFields = []): BackendUserAuthentication
    {
        $editor = self::createStub(BackendUserAuthentication::class);
        $editor->method('isAdmin')->willReturn(false);
        $editor->method('check')->willReturnCallback(
            static fn(string $type, string $value): bool => match ($type) {
                'tables_select' => in_array($value, $tablesSelect, true),
                'non_exclude_fields' => in_array($value, $nonExcludeFields, true),
                default => false,
            },
        );
        $editor->method('getModuleData')->willReturn($displayFields);

        return $editor;
    }
}
