<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\SingletonInterface;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Groups connected translations onto default-language records for alternative views.
 */
final readonly class RecordTranslationGroupingService implements SingletonInterface
{
    public function __construct(
        private RecordViewEnrichmentService $viewEnrichmentService,
        private RecordSortingService $recordSortingService,
    ) {}

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array<int, array<string, mixed>>
     */
    public function groupTranslationsOnRecords(
        array $records,
        string $tableName,
        int $pageId,
        RecordGridDataProvider $dataProvider,
        RecordViewEnrichmentContext $context,
    ): array {
        if (!$dataProvider->isLanguageAwareTable($tableName)) {
            return $records;
        }

        $langFields = $dataProvider->getLanguageFields($tableName);
        $languageField = $langFields['languageField'];
        $transOrigPointerField = $langFields['transOrigPointerField'];

        if ($languageField === '' || $transOrigPointerField === '') {
            return $records;
        }

        $defaultRecords = [];
        $freeTranslations = [];

        foreach ($records as $record) {
            $rawRecord = is_array($record['rawRecord'] ?? null) ? $record['rawRecord'] : [];
            $langUidRaw = $rawRecord[$languageField] ?? 0;
            $langUid = is_numeric($langUidRaw) ? (int)$langUidRaw : 0;
            $parentPointerRaw = $rawRecord[$transOrigPointerField] ?? 0;
            $parentPointer = is_numeric($parentPointerRaw) ? (int)$parentPointerRaw : 0;

            if ($langUid === 0 || $langUid === -1) {
                $record['translations'] = [];
                $record['isFreeTranslation'] = false;
                $defaultRecords[] = $record;
            } elseif ($parentPointer === 0) {
                $record['isFreeTranslation'] = true;
                $record['translations'] = [];
                $freeTranslations[] = $record;
            }
        }

        /** @var array<int, array<int, true>> $parentUidsByPageSet */
        $parentUidsByPageSet = [];
        /** @var array<int, list<int>> $lookupUidsByDefaultIndex */
        $lookupUidsByDefaultIndex = [];
        foreach ($defaultRecords as $index => $recordEntry) {
            $rawRecord = is_array($recordEntry['rawRecord'] ?? null) ? $recordEntry['rawRecord'] : [];
            $shownUid = ArrayUtility::intValue($recordEntry['uid'] ?? null);
            $liveUid = (int)$this->recordSortingService->getWorkspaceRecordIdentity($rawRecord, $shownUid);
            $lookupUids = array_values(array_unique(array_filter(
                [$shownUid, $liveUid],
                static fn(int $candidate): bool => $candidate > 0,
            )));
            $lookupUidsByDefaultIndex[$index] = $lookupUids;
            if ($lookupUids === []) {
                continue;
            }
            $parentPid = ArrayUtility::intValue($rawRecord['pid'] ?? ($recordEntry['pid'] ?? null), $pageId);
            foreach ($lookupUids as $lookupUid) {
                $parentUidsByPageSet[$parentPid][$lookupUid] = true;
            }
        }

        /** @var array<int, list<int>> $parentUidsByPage */
        $parentUidsByPage = [];
        foreach ($parentUidsByPageSet as $parentPid => $uidSet) {
            $parentUidsByPage[$parentPid] = array_keys($uidSet);
        }

        $translatedByParent = [];
        if ($parentUidsByPage !== []) {
            $translationsGrouped = $dataProvider->getTranslationsForRecordsByPage($tableName, $parentUidsByPage, $pageId);
            $translatedByParent = $this->enrichTranslationsWithLanguage(
                $translationsGrouped,
                $tableName,
                $languageField,
                $context,
            );
        }

        $translationLanguages = $this->getTranslationLanguages($context);

        foreach ($defaultRecords as $index => &$defaultRecord) {
            $shownUid = ArrayUtility::intValue($defaultRecord['uid'] ?? null);
            $translated = [];
            foreach ($lookupUidsByDefaultIndex[$index] ?? [] as $lookupUid) {
                foreach ($translatedByParent[$lookupUid] ?? [] as $langUid => $translation) {
                    if (!isset($translated[$langUid])) {
                        $translated[$langUid] = $translation;
                    }
                }
            }
            $defaultRecord['translations'] = $this->buildTranslationSlots(
                $tableName,
                $shownUid,
                $translated,
                $translationLanguages,
                $context,
            );
            $defaultRecord['translatedCount'] = count(array_filter(
                $defaultRecord['translations'],
                static fn(array $slot): bool => ($slot['state'] ?? '') === 'translated',
            ));
            $defaultRecord['untranslatedCount'] = count($defaultRecord['translations']) - $defaultRecord['translatedCount'];
        }
        unset($defaultRecord);

        return array_merge($defaultRecords, $freeTranslations);
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $translationsGrouped
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function enrichTranslationsWithLanguage(
        array $translationsGrouped,
        string $tableName,
        string $languageField,
        RecordViewEnrichmentContext $context,
    ): array {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication) {
            return [];
        }

        $siteLanguages = $context->pageContext->site->getAvailableLanguages(
            $backendUser,
            false,
            $context->pageContext->pageId,
        );
        $enriched = [];

        foreach ($translationsGrouped as $parentUid => $translations) {
            $perLang = [];
            foreach ($translations as $translation) {
                $rawRecord = is_array($translation['rawRecord'] ?? null) ? $translation['rawRecord'] : [];
                $langUidRaw = $rawRecord[$languageField] ?? 0;
                $langUid = is_numeric($langUidRaw) ? (int)$langUidRaw : 0;

                $translation['sysLanguageUid'] = $langUid;
                $translation['languageFlagIdentifier'] = '';
                $translation['languageTitle'] = '';
                $translation['orphanedLanguageWarning'] = '';

                $languageIsConfigured = false;
                foreach ($siteLanguages as $siteLanguage) {
                    if ($siteLanguage->getLanguageId() === $langUid) {
                        $translation['languageFlagIdentifier'] = $siteLanguage->getFlagIdentifier();
                        $translation['languageTitle'] = $siteLanguage->getTitle();
                        $languageIsConfigured = true;
                        break;
                    }
                }

                $typedRawRecord = ArrayUtility::stringKeyArray($rawRecord);
                $orphanedWarning = $this->viewEnrichmentService->resolveOrphanedLanguageWarning(
                    $tableName,
                    $typedRawRecord,
                    $langUid,
                    $languageIsConfigured,
                    $context,
                );
                if ($orphanedWarning !== '') {
                    $translation['orphanedLanguageWarning'] = $orphanedWarning;
                    if (!$languageIsConfigured) {
                        $translation['languageTitle'] = $orphanedWarning;
                    }
                }

                $translation = $this->viewEnrichmentService->enrichRecordWithEditUrls($translation, $context);
                $translation['title'] = BackendUtility::getRecordTitle($tableName, $rawRecord, false, true);
                $translation['permissions'] = $this->viewEnrichmentService->computeRecordPermissions(
                    $tableName,
                    $typedRawRecord,
                    $context,
                );
                $perLang[$langUid] = $translation;
            }
            $enriched[(int)$parentUid] = $perLang;
        }

        return $enriched;
    }

    /**
     * @return array<int, array{id:int, title:string, flagIdentifier:string}>
     */
    private function getTranslationLanguages(RecordViewEnrichmentContext $context): array
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication) {
            return [];
        }

        $siteLanguages = $context->pageContext->site->getAvailableLanguages(
            $backendUser,
            false,
            $context->pageContext->pageId,
        );
        $selectedLanguageIds = $context->pageContext->selectedLanguageIds;

        $languages = [];
        foreach ($siteLanguages as $siteLanguage) {
            $languageId = $siteLanguage->getLanguageId();
            if ($languageId <= 0) {
                continue;
            }
            if (!$backendUser->checkLanguageAccess($languageId)) {
                continue;
            }
            if ($selectedLanguageIds !== [] && !in_array($languageId, $selectedLanguageIds, true)) {
                continue;
            }
            $languages[$languageId] = [
                'id' => $languageId,
                'title' => $siteLanguage->getTitle(),
                'flagIdentifier' => $siteLanguage->getFlagIdentifier(),
            ];
        }

        ksort($languages);

        return $languages;
    }

    /**
     * @param array<int, array<string, mixed>> $translationsByLanguage
     * @param array<int, array{id:int, title:string, flagIdentifier:string}> $languages
     * @return array<int, array<string, mixed>>
     */
    private function buildTranslationSlots(
        string $tableName,
        int $parentUid,
        array $translationsByLanguage,
        array $languages,
        RecordViewEnrichmentContext $context,
    ): array {
        $backendUser = $this->getBackendUser();
        $slots = [];
        foreach ($languages as $language) {
            $languageId = $language['id'];
            if (isset($translationsByLanguage[$languageId])) {
                $translation = $translationsByLanguage[$languageId];
                $translation['state'] = 'translated';
                $translation['languageId'] = $languageId;
                if (($translation['languageFlagIdentifier'] ?? '') === '') {
                    $translation['languageFlagIdentifier'] = $language['flagIdentifier'];
                }
                if (($translation['languageTitle'] ?? '') === '') {
                    $translation['languageTitle'] = $language['title'];
                }
                $slots[] = $translation;
                continue;
            }

            $slots[] = [
                'state' => 'untranslated',
                'languageId' => $languageId,
                'languageTitle' => $language['title'],
                'languageFlagIdentifier' => $language['flagIdentifier'],
                'orphanedLanguageWarning' => '',
                'parentTable' => $tableName,
                'parentUid' => $parentUid,
                'permissions' => [
                    'canEdit' => false,
                    'canDelete' => false,
                    'canToggleVisibility' => false,
                    'canLocalize' => $backendUser instanceof BackendUserAuthentication
                        && $backendUser->checkLanguageAccess($languageId)
                        && $backendUser->check('tables_modify', $tableName),
                ],
            ];
        }

        // Mirror TYPO3 core: existing connected translations on the listed page
        // in orphaned languages are shown even though those languages are not
        // selectable in the docheader language menu (no untranslated placeholders).
        if ($tableName !== 'pages' && $context->orphanedLanguageIds !== []) {
            $orphanedSlots = [];
            foreach ($translationsByLanguage as $languageId => $translation) {
                if (isset($languages[$languageId]) || !in_array($languageId, $context->orphanedLanguageIds, true)) {
                    continue;
                }
                $rawRecord = is_array($translation['rawRecord'] ?? null) ? $translation['rawRecord'] : [];
                $recordPid = $rawRecord['pid'] ?? ($translation['pid'] ?? null);
                if (!is_numeric($recordPid) || (int)$recordPid !== $context->pageContext->pageId) {
                    continue;
                }
                $translation['state'] = 'translated';
                $translation['languageId'] = $languageId;
                $orphanedSlots[$languageId] = $translation;
            }
            ksort($orphanedSlots);
            foreach ($orphanedSlots as $translation) {
                $slots[] = $translation;
            }
        }

        return $slots;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
