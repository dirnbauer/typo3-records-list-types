<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service;

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\StringType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Schema\Field\CategoryFieldType;
use TYPO3\CMS\Core\Schema\Field\FieldCollection;
use TYPO3\CMS\Core\Schema\Field\NoneFieldType;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class RecordFilterConfigurationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $admin;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']['tx_demo'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    #[Test]
    public function resolveFieldsResolvesCategoryAliasFromPreparedTcaSchema(): void
    {
        $subject = $this->createSubject($this->createSchema([
            'categories' => $this->createCategoryField('categories', 'manyToMany'),
        ]), ['categories']);

        self::assertSame(['categories'], $subject->resolveFields('tx_demo', 'categories'));
    }

    #[Test]
    public function resolveFieldsResolvesSingularCategoryAliasFromPreparedTcaSchema(): void
    {
        $subject = $this->createSubject($this->createSchema([
            'category' => $this->createCategoryField('category', 'manyToMany'),
        ]), ['category']);

        self::assertSame(['category'], $subject->resolveFields('tx_demo', 'category'));
    }

    #[Test]
    public function resolveFieldsIgnoresOneToManyCategoryFields(): void
    {
        $subject = $this->createSubject($this->createSchema([
            'selected_category' => $this->createCategoryField('selected_category', 'oneToMany'),
        ]), ['selected_category']);

        self::assertSame([], $subject->resolveFields('tx_demo', 'categories'));
    }

    #[Test]
    public function fieldExistsReturnsFalseForTcaColumnWithoutDatabaseColumn(): void
    {
        $subject = $this->createSubject($this->createSchema([
            'virtual_note' => new NoneFieldType('virtual_note', ['type' => 'none', 'label' => 'Virtual note']),
        ]), ['uid', 'pid']);

        self::assertFalse($subject->fieldExists('tx_demo', 'virtual_note'));
        self::assertTrue($subject->fieldExists('tx_demo', 'uid'));
    }

    /**
     * @param array<string, \TYPO3\CMS\Core\Schema\Field\FieldTypeInterface> $fields
     */
    private function createSchema(array $fields): TcaSchema
    {
        return new TcaSchema('tx_demo', new FieldCollection($fields), []);
    }

    private function createCategoryField(string $name, string $relationship): CategoryFieldType
    {
        return new CategoryFieldType($name, [
            'type' => 'category',
            'label' => 'Categories',
            'relationship' => $relationship,
        ], []);
    }

    /**
     * @param list<string> $databaseColumns
     */
    private function createSubject(TcaSchema $schema, array $databaseColumns = []): RecordFilterConfigurationService
    {
        $schemaFactory = $this->createMock(TcaSchemaFactory::class);
        $schemaFactory->expects($this->atLeastOnce())->method('has')->with('tx_demo')->willReturn(true);
        $schemaFactory->expects($this->atLeastOnce())->method('get')->with('tx_demo')->willReturn($schema);

        $columns = [];
        foreach ($databaseColumns as $columnName) {
            $type = in_array($columnName, ['uid', 'pid', 'categories', 'category', 'selected_category'], true)
                ? new IntegerType()
                : new StringType();
            $columns[] = new Column($columnName, $type);
        }
        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableColumnsByUnquotedName')->willReturn($columns);
        $connection = self::createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connectionPool = self::createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $tcaConfigService = new TcaTableConfigurationService();

        return new RecordFilterConfigurationService(
            $schemaFactory,
            $connectionPool,
            $tcaConfigService,
            new Context(),
            new RecordFilterProviderResolver(
                static fn(): array => [],
                static fn(): bool => false,
            ),
            new RecordFieldPermissionService($schemaFactory, $tcaConfigService),
        );
    }
}
