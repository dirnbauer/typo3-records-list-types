<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * PSR-14 event dispatched before an alternative Records module view renders
 * its Fluid template.
 *
 * Listeners can inspect the active view mode, page, table, request, and
 * prepared template variables, and add, replace, or remove variables before
 * they are assigned to the Fluid view.
 */
final class ModifyRecordViewVariablesEvent
{
    /**
     * @param array<string, mixed> $variables
     */
    public function __construct(
        private readonly string $viewMode,
        private readonly int $pageId,
        private readonly string $table,
        private readonly ServerRequestInterface $request,
        private array $variables,
    ) {}

    public function getViewMode(): string
    {
        return $this->viewMode;
    }

    public function getPageId(): int
    {
        return $this->pageId;
    }

    /**
     * Currently filtered table name, or empty string in all-tables mode.
     */
    public function getTable(): string
    {
        return $this->table;
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    /**
     * @return array<string, mixed>
     */
    public function getVariables(): array
    {
        return $this->variables;
    }

    public function getVariable(string $name): mixed
    {
        return $this->variables[$name] ?? null;
    }

    public function hasVariable(string $name): bool
    {
        return array_key_exists($name, $this->variables);
    }

    public function setVariable(string $name, mixed $value): void
    {
        $this->variables[$name] = $value;
    }

    public function removeVariable(string $name): void
    {
        unset($this->variables[$name]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function setVariables(array $variables): void
    {
        $this->variables = $variables;
    }
}
