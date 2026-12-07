<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Utility\MathUtility;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

/**
 * Closes georgringer/recordlist-filter's sheet and save routes unless the
 * resolved filter provider for the requested page is `recordlist_filter` and
 * the authenticated backend user has access to the Records module and read
 * access to that page (page 0 only for admins).
 */
final readonly class RecordlistFilterRouteGuardMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const array GUARDED_ROUTE_IDENTIFIERS = [
        'recordlist_filter_sheet',
        'ajax_recordlist_filter_save',
    ];

    public function __construct(
        private RecordFilterProviderResolver $providerResolver,
        private ModuleProvider $moduleProvider,
        private PageAccessResolver $pageAccessResolver,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = $request->getAttribute('route');
        if (!$route instanceof Route) {
            return $handler->handle($request);
        }

        $identifier = $route->getOption('_identifier');
        if (!is_string($identifier) || !in_array($identifier, self::GUARDED_ROUTE_IDENTIFIERS, true)) {
            return $handler->handle($request);
        }

        $backendUser = $this->getBackendUser();
        if (
            !$backendUser instanceof BackendUserAuthentication
            || !isset($backendUser->user['uid'])
            || !$this->moduleProvider->accessGranted(Constants::MODULE_ROUTE, $backendUser)
        ) {
            return $this->forbiddenResponse($route);
        }

        $pageId = $this->extractPageId($request);
        if ($pageId === null) {
            return $this->forbiddenResponse($route);
        }

        $resolvedPageId = $this->pageAccessResolver->resolveAccessibleLivePageId($pageId, $backendUser);
        if ($resolvedPageId === null) {
            return $this->forbiddenResponse($route);
        }

        if (!$this->providerResolver->isRecordlistFilterActive($resolvedPageId)) {
            return $this->forbiddenResponse($route);
        }

        $queryParams = $request->getQueryParams();
        $queryParams['id'] = (string)$resolvedPageId;

        return $handler->handle($request->withQueryParams($queryParams));
    }

    private function extractPageId(ServerRequestInterface $request): ?int
    {
        $queryParams = $request->getQueryParams();
        if (!array_key_exists('id', $queryParams)) {
            return null;
        }

        $rawPageId = $queryParams['id'];
        if (!is_scalar($rawPageId)) {
            return null;
        }

        $trimmed = trim((string)$rawPageId);
        if ($trimmed === '' || !MathUtility::canBeInterpretedAsInteger($trimmed)) {
            return null;
        }

        $pageId = (int)$trimmed;

        return $pageId >= 0 ? $pageId : null;
    }

    private function forbiddenResponse(Route $route): ResponseInterface
    {
        if ((bool)($route->getOption('ajax') ?? false)
            || $route->getOption('_identifier') === 'ajax_recordlist_filter_save'
        ) {
            return new JsonResponse(['success' => false], 403);
        }

        return new Response(null, 403);
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
