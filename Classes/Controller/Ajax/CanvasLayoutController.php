<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Controller\Ajax;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasConfigurationService;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutValidator;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;

/**
 * AJAX endpoints for persisting and resetting per-user Canvas card arrangements.
 */
final readonly class CanvasLayoutController
{
    private const string LABEL_DOMAIN = 'records_list_types.messages';

    public function __construct(
        private CanvasLayoutRepository $layoutRepository,
        private CanvasLayoutValidator $validator,
        private CanvasConfigurationService $canvasConfigurationService,
        private ViewModeResolver $viewModeResolver,
        private ModuleProvider $moduleProvider,
        private TcaSchemaFactory $tcaSchemaFactory,
        private LanguageServiceFactory $languageServiceFactory,
        private LoggerInterface $logger,
    ) {}

    /**
     * Save (merge) card positions for the current backend user, page and scope.
     *
     * Expects POST with JSON body: {"pageId": int, "scope": string, "positions": {"<table>:<uid>": [x, y], ...}}
     */
    public function saveAction(ServerRequestInterface $request): ResponseInterface
    {
        $authorized = $this->authorizeAndParseRequest($request);
        if ($authorized instanceof ResponseInterface) {
            return $authorized;
        }

        if (!property_exists($authorized['payload'], 'positions')) {
            return $this->errorResponse(400, $this->translate('canvasLayout.error.invalidPositions'));
        }

        $validation = $this->validator->validatePositions($authorized['payload']->positions, $authorized['scope']);
        if (!$validation['valid']) {
            $message = match ($validation['reason']) {
                CanvasLayoutValidator::REASON_TOO_MANY_POSITIONS => $this->translate(
                    'canvasLayout.error.tooManyPositions',
                    ['limit' => CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST],
                ),
                CanvasLayoutValidator::REASON_INVALID_POSITIONS => $this->translate(
                    'canvasLayout.error.invalidPositions',
                ),
            };

            return $this->errorResponse(400, $message);
        }

        try {
            $persisted = $this->layoutRepository->mergeSave(
                $authorized['backendUserId'],
                $authorized['pageId'],
                $authorized['scope'],
                $validation['positions'],
            );
        } catch (\Throwable $exception) {
            $this->logger->error('Failed to save canvas layout', [
                'exception' => $exception,
                'pageId' => $authorized['pageId'],
                'scope' => $authorized['scope'],
            ]);

            return $this->errorResponse(500, $this->translate('canvasLayout.error.storageFailed'));
        }

        if (!$persisted) {
            return $this->errorResponse(409, $this->translate('canvasLayout.notice.schemaMissing'));
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * Delete the stored arrangement for the current backend user, page and scope.
     *
     * Expects POST with JSON body: {"pageId": int, "scope": string}
     */
    public function resetAction(ServerRequestInterface $request): ResponseInterface
    {
        $authorized = $this->authorizeAndParseRequest($request);
        if ($authorized instanceof ResponseInterface) {
            return $authorized;
        }

        try {
            $persisted = $this->layoutRepository->delete(
                $authorized['backendUserId'],
                $authorized['pageId'],
                $authorized['scope'],
            );
        } catch (\Throwable $exception) {
            $this->logger->error('Failed to reset canvas layout', [
                'exception' => $exception,
                'pageId' => $authorized['pageId'],
                'scope' => $authorized['scope'],
            ]);

            return $this->errorResponse(500, $this->translate('canvasLayout.error.storageFailed'));
        }

        if (!$persisted) {
            return $this->errorResponse(409, $this->translate('canvasLayout.notice.schemaMissing'));
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * @return ResponseInterface|array{
     *     backendUserId: int,
     *     pageId: int,
     *     scope: string,
     *     payload: \stdClass,
     * }
     */
    private function authorizeAndParseRequest(ServerRequestInterface $request): ResponseInterface|array
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->errorResponse(
                405,
                $this->translate('canvasLayout.error.methodNotAllowed'),
                ['Allow' => 'POST'],
            );
        }

        $backendUser = $this->getBackendUser();
        $backendUserId = $backendUser instanceof BackendUserAuthentication
            ? (int)($backendUser->user['uid'] ?? 0)
            : 0;
        if (!$backendUser instanceof BackendUserAuthentication || $backendUserId <= 0) {
            return $this->errorResponse(401, $this->translate('canvasLayout.error.authenticationRequired'));
        }

        if (!$this->moduleProvider->accessGranted(Constants::MODULE_ROUTE, $backendUser)) {
            return $this->errorResponse(403, $this->translate('canvasLayout.error.accessDenied'));
        }

        $rawBody = $this->readBoundedRequestBody($request);
        if ($rawBody === null) {
            return $this->errorResponse(413, $this->translate('canvasLayout.error.invalidRequest'));
        }

        $payload = $this->validator->decodeJsonObject($rawBody);
        if ($payload === null || !property_exists($payload, 'pageId') || !property_exists($payload, 'scope')) {
            return $this->errorResponse(400, $this->translate('canvasLayout.error.invalidRequest'));
        }

        $pageId = $this->validator->validatePageId($payload->pageId);
        if ($pageId === null || !is_string($payload->scope) || $payload->scope === '') {
            return $this->errorResponse(400, $this->translate('canvasLayout.error.invalidRequest'));
        }

        if (!$this->canReadPage($pageId, $backendUser)) {
            return $this->errorResponse(403, $this->translate('canvasLayout.error.accessDenied'));
        }

        if (
            !$this->viewModeResolver->isModeAllowed('canvas', $pageId)
            || !$this->canvasConfigurationService->isPersistLayoutEnabled($pageId)
        ) {
            return $this->errorResponse(403, $this->translate('canvasLayout.error.persistenceDisabled'));
        }

        $scope = $this->validator->validateScope($payload->scope);
        if ($scope === null) {
            return $this->errorResponse(400, $this->translate('canvasLayout.error.invalidRequest'));
        }

        if ($scope !== '*' && !$this->canReadTable($scope, $backendUser)) {
            return $this->errorResponse(403, $this->translate('canvasLayout.error.accessDenied'));
        }

        return [
            'backendUserId' => $backendUserId,
            'pageId' => $pageId,
            'scope' => $scope,
            'payload' => $payload,
        ];
    }

    /**
     * Read at most `CanvasLayoutValidator::MAX_REQUEST_BODY_BYTES` bytes from
     * the request body stream; returns `null` when the payload exceeds the limit.
     */
    private function readBoundedRequestBody(ServerRequestInterface $request): ?string
    {
        $limit = CanvasLayoutValidator::MAX_REQUEST_BODY_BYTES;
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $declaredSize = $body->getSize();
        if ($declaredSize !== null && $declaredSize > $limit) {
            return null;
        }

        $buffer = '';
        $remaining = $limit + 1;
        while (!$body->eof() && $remaining > 0) {
            $chunk = $body->read($remaining);
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
            $remaining = ($limit + 1) - strlen($buffer);
        }

        if (strlen($buffer) > $limit) {
            return null;
        }

        return $buffer;
    }

    private function canReadPage(int $pageId, BackendUserAuthentication $backendUser): bool
    {
        if ($pageId === 0) {
            return $backendUser->isAdmin();
        }

        $permsClause = $backendUser->getPagePermsClause(Permission::PAGE_SHOW);
        $pageRecord = BackendUtility::readPageAccess($pageId, $permsClause);
        if (!is_array($pageRecord)) {
            return false;
        }

        return (new Permission($backendUser->calcPerms($pageRecord)))->showPagePermissionIsGranted();
    }

    private function canReadTable(string $tableName, BackendUserAuthentication $backendUser): bool
    {
        if ($backendUser->isAdmin()) {
            return true;
        }

        if (!$this->tcaSchemaFactory->has($tableName)) {
            return false;
        }

        if ($this->tcaSchemaFactory->get($tableName)->hasCapability(TcaSchemaCapability::AccessAdminOnly)) {
            return false;
        }

        return $backendUser->check('tables_select', $tableName);
    }

    /**
     * @param array<string, string> $headers
     */
    private function errorResponse(int $statusCode, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => $message,
        ], $statusCode, $headers);
    }

    /**
     * @param array<string, int|string> $arguments
     */
    private function translate(string $key, array $arguments = []): string
    {
        $languageService = $this->resolveLanguageService();
        $translated = $languageService->translate($key, self::LABEL_DOMAIN, $arguments);

        return is_string($translated) || $translated instanceof \Stringable ? (string)$translated : '';
    }

    private function resolveLanguageService(): LanguageService
    {
        $lang = $GLOBALS['LANG'] ?? null;
        if ($lang instanceof LanguageService) {
            return $lang;
        }

        $backendUser = $this->getBackendUser();
        if ($backendUser instanceof BackendUserAuthentication) {
            return $this->languageServiceFactory->createFromUserPreferences($backendUser);
        }

        return $this->languageServiceFactory->create('en');
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
