<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Schema\Field\FieldCollection;
use TYPO3\CMS\Core\Schema\Field\FlexFormFieldType;
use TYPO3\CMS\Core\Schema\Field\InputFieldType;
use TYPO3\CMS\Core\Schema\Field\LanguageFieldType;
use TYPO3\CMS\Core\Schema\Field\NoneFieldType;
use TYPO3\CMS\Core\Schema\Field\PassthroughFieldType;
use TYPO3\CMS\Core\Schema\Field\PasswordFieldType;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class RecordFieldPermissionServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER'], $GLOBALS['TCA']['tx_demo']);
        parent::tearDown();
    }

    #[Test]
    public function failsClosedWithoutBackendUser(): void
    {
        unset($GLOBALS['BE_USER']);
        $subject = $this->createSubject();

        self::assertFalse($subject->canUserReadTable('tx_demo'));
        self::assertFalse($subject->canUserReadField('tx_demo', 'title'));
        self::assertFalse($subject->canUserReadField('tx_demo', 'secret'));
    }

    #[Test]
    public function adminMayReadAllTablesAndExcludeFields(): void
    {
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        $subject = $this->createSubject();

        self::assertTrue($subject->canUserReadTable('tx_demo', $admin));
        self::assertTrue($subject->canUserReadField('tx_demo', 'title', $admin));
        self::assertTrue($subject->canUserReadField('tx_demo', 'secret', $admin));
    }

    #[Test]
    public function editorNeedsTablesSelectAndNonExcludeFieldGrant(): void
    {
        $editor = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        $subject = $this->createSubject();

        self::assertTrue($subject->canUserReadTable('tx_demo', $editor));
        self::assertFalse($subject->canUserReadTable('tx_other', $editor));
        self::assertTrue($subject->canUserReadField('tx_demo', 'title', $editor));
        self::assertFalse($subject->canUserReadField('tx_demo', 'secret', $editor));

        $granted = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: ['tx_demo:secret']);
        self::assertTrue($subject->canUserReadField('tx_demo', 'secret', $granted));

        $noTable = $this->createEditor(tablesSelect: [], nonExcludeFields: ['tx_demo:secret']);
        self::assertFalse($subject->canUserReadField('tx_demo', 'title', $noTable));
        self::assertFalse($subject->canUserReadField('tx_demo', 'secret', $noTable));
    }

    #[Test]
    public function filterRawRecordForViewRemovesUnreadableExcludeFieldsAndPasswords(): void
    {
        $editor = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        $subject = $this->createSubject();
        $row = [
            'uid' => 1,
            'title' => 'Public',
            'secret' => 'Confidential',
            'password' => '$argon2i$hash',
        ];

        self::assertSame(
            ['uid' => 1, 'title' => 'Public'],
            $subject->filterRawRecordForView('tx_demo', $row, $editor),
        );
        self::assertSame(
            ['uid' => 1, 'title' => 'Public', 'secret' => 'Confidential'],
            $subject->filterRawRecordForView('tx_demo', $row, $admin),
        );
    }

    #[Test]
    public function sanitizeRecordsForViewSanitizesParentRecordsAndTranslationSlots(): void
    {
        $editor = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        $subject = $this->createSubject();

        $records = [
            [
                'uid' => 1,
                'hidden' => true,
                'rawRecord' => [
                    'uid' => 1,
                    'title' => 'Public Parent',
                    'secret' => 'Parent Secret',
                    'password' => '$argon2i$parent',
                ],
                'translations' => [
                    [
                        'state' => 'translated',
                        'uid' => 2,
                        'rawRecord' => [
                            'uid' => 2,
                            'title' => 'Public Translation',
                            'secret' => 'Translation Secret',
                            'password' => '$argon2i$translation',
                        ],
                    ],
                    [
                        'state' => 'untranslated',
                        'languageId' => 2,
                    ],
                ],
            ],
        ];

        $sanitized = $subject->sanitizeRecordsForView('tx_demo', $records, $editor);

        self::assertTrue($sanitized[0]['hidden']);
        self::assertSame(['uid' => 1, 'title' => 'Public Parent'], $sanitized[0]['rawRecord']);
        self::assertIsArray($sanitized[0]['translations']);
        self::assertSame(['uid' => 2, 'title' => 'Public Translation'], $sanitized[0]['translations'][0]['rawRecord']);
        self::assertSame('untranslated', $sanitized[0]['translations'][1]['state']);
    }

    #[Test]
    public function filterRawRecordForViewDropsDiffSourceFlexFormLocalizationStateNoneAndUserSecretBlobs(): void
    {
        $schema = new TcaSchema('tx_demo', new FieldCollection([
            'title' => new InputFieldType('title', ['type' => 'input']),
            'secret' => new InputFieldType('secret', ['type' => 'input', 'exclude' => true]),
            'sys_language_uid' => new LanguageFieldType('sys_language_uid', ['type' => 'language']),
            'l10n_parent' => new InputFieldType('l10n_parent', ['type' => 'input']),
            'custom_diffsource' => new PassthroughFieldType('custom_diffsource', ['type' => 'passthrough']),
            'pi_flexform' => new FlexFormFieldType('pi_flexform', ['type' => 'flex']),
            'virtual_none' => new NoneFieldType('virtual_none', ['type' => 'none']),
            'internal_pass' => new PassthroughFieldType('internal_pass', ['type' => 'passthrough']),
        ]), [
            'languageField' => 'sys_language_uid',
            'transOrigPointerField' => 'l10n_parent',
            'transOrigDiffSourceField' => 'custom_diffsource',
        ]);

        $feSchema = new TcaSchema('fe_users', new FieldCollection([
            'username' => new InputFieldType('username', ['type' => 'input']),
        ]), []);
        $beSchema = new TcaSchema('be_users', new FieldCollection([
            'username' => new InputFieldType('username', ['type' => 'input']),
        ]), []);

        $schemaFactory = self::createStub(TcaSchemaFactory::class);
        $schemaFactory->method('has')->willReturnCallback(
            static fn(string $table): bool => in_array($table, ['tx_demo', 'fe_users', 'be_users'], true),
        );
        $schemaFactory->method('get')->willReturnCallback(
            static fn(string $table): TcaSchema => match ($table) {
                'fe_users' => $feSchema,
                'be_users' => $beSchema,
                default => $schema,
            },
        );

        $subject = new RecordFieldPermissionService($schemaFactory, new TcaTableConfigurationService());
        $editor = $this->createEditor(tablesSelect: ['tx_demo', 'fe_users', 'be_users'], nonExcludeFields: []);
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        $row = [
            'uid' => 10,
            'title' => 'Visible',
            'secret' => 'Confidential',
            'custom_diffsource' => '{"secret":"Confidential"}',
            'l10n_state' => '{"secret":"custom"}',
            'pi_flexform' => '<T3FlexForms/>',
            'virtual_none' => 'internal-none',
            'internal_pass' => 'internal-pass',
        ];

        self::assertSame(
            ['uid' => 10, 'title' => 'Visible'],
            $subject->filterRawRecordForView('tx_demo', $row, $editor),
        );
        self::assertSame(
            ['uid' => 10, 'title' => 'Visible', 'secret' => 'Confidential', 'internal_pass' => 'internal-pass'],
            $subject->filterRawRecordForView('tx_demo', $row, $admin),
        );

        // User account secret blobs (fe_users / be_users) are always stripped even without TCA column definitions.
        $feRow = ['uid' => 5, 'username' => 'alice', 'mfa' => '{"totp":"secret"}', 'uc' => 'a:0:{}'];
        self::assertSame(['uid' => 5, 'username' => 'alice'], $subject->filterRawRecordForView('fe_users', $feRow, $editor));
        self::assertSame(['uid' => 5, 'username' => 'alice'], $subject->filterRawRecordForView('fe_users', $feRow, $admin));

        $beRow = ['uid' => 1, 'username' => 'admin', 'mfa' => '{"totp":"secret"}', 'uc' => 'a:0:{}', 'user_settings' => '{"email":"a@b.c"}'];
        self::assertSame(['uid' => 1, 'username' => 'admin'], $subject->filterRawRecordForView('be_users', $beRow, $admin));
    }

    #[Test]
    public function filterRawRecordForViewDropsUnmappedNonTcaDatabaseColumns(): void
    {
        $GLOBALS['TCA']['tx_demo'] = [
            'ctrl' => [
                'label' => 'title',
                'crdate' => 'crdate',
                'tstamp' => 'tstamp',
            ],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
            ],
        ];

        $editor = $this->createEditor(tablesSelect: ['tx_demo'], nonExcludeFields: []);
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        $subject = $this->createSubject();
        $row = [
            'uid' => 7,
            'pid' => 2,
            'title' => 'Visible',
            'crdate' => 1700000000,
            'tstamp' => 1700000100,
            't3ver_state' => 0,
            '_ORIG_uid' => 7,
            'felogin_forgotHash' => 'secret-reset-hash',
            'custom_unmapped_token' => 'opaque-secret',
        ];
        $expected = [
            'uid' => 7,
            'pid' => 2,
            'title' => 'Visible',
            'crdate' => 1700000000,
            'tstamp' => 1700000100,
            't3ver_state' => 0,
            '_ORIG_uid' => 7,
        ];

        self::assertSame($expected, $subject->filterRawRecordForView('tx_demo', $row, $editor));
        self::assertSame($expected, $subject->filterRawRecordForView('tx_demo', $row, $admin));
    }

    private function createSubject(): RecordFieldPermissionService
    {
        $schema = new TcaSchema('tx_demo', new FieldCollection([
            'title' => new InputFieldType('title', ['type' => 'input']),
            'secret' => new InputFieldType('secret', ['type' => 'input', 'exclude' => true]),
            'password' => new PasswordFieldType('password', ['type' => 'password']),
        ]), []);

        $feSchema = new TcaSchema('fe_users', new FieldCollection([
            'username' => new InputFieldType('username', ['type' => 'input']),
        ]), []);
        $beSchema = new TcaSchema('be_users', new FieldCollection([
            'username' => new InputFieldType('username', ['type' => 'input']),
        ]), []);

        $schemaFactory = self::createStub(TcaSchemaFactory::class);
        $schemaFactory->method('has')->willReturnCallback(
            static fn(string $table): bool => in_array($table, ['tx_demo', 'fe_users', 'be_users'], true),
        );
        $schemaFactory->method('get')->willReturnCallback(
            static fn(string $table): TcaSchema => match ($table) {
                'fe_users' => $feSchema,
                'be_users' => $beSchema,
                default => $schema,
            },
        );

        return new RecordFieldPermissionService($schemaFactory, new TcaTableConfigurationService());
    }

    /**
     * @param list<string> $tablesSelect
     * @param list<string> $nonExcludeFields
     */
    private function createEditor(array $tablesSelect, array $nonExcludeFields): BackendUserAuthentication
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

        return $editor;
    }
}
