<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class QueryLogStatement extends AbstractStatementMiddleware
{
    public function __construct(
        Statement $statement,
        private readonly string $sql,
    ) {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        $index = QueryLog::record($this->sql);

        return new QueryLogResult(parent::execute(), $index);
    }
}
