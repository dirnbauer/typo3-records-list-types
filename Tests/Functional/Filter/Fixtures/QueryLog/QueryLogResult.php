<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog;

use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Result;

final class QueryLogResult extends AbstractResultMiddleware
{
    public function __construct(
        Result $wrappedResult,
        private readonly ?int $entryIndex,
    ) {
        parent::__construct($wrappedResult);
    }

    public function fetchNumeric(): array|false
    {
        $row = parent::fetchNumeric();
        if ($row !== false && $this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, 1);
        }

        return $row;
    }

    public function fetchAssociative(): array|false
    {
        $row = parent::fetchAssociative();
        if ($row !== false && $this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, 1);
        }

        return $row;
    }

    public function fetchOne(): mixed
    {
        $value = parent::fetchOne();
        if ($value !== false && $this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, 1);
        }

        return $value;
    }

    public function fetchAllNumeric(): array
    {
        $rows = parent::fetchAllNumeric();
        if ($this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, count($rows));
        }

        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        $rows = parent::fetchAllAssociative();
        if ($this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, count($rows));
        }

        return $rows;
    }

    public function fetchFirstColumn(): array
    {
        $rows = parent::fetchFirstColumn();
        if ($this->entryIndex !== null) {
            QueryLog::recordFetchedRows($this->entryIndex, count($rows));
        }

        return $rows;
    }
}
