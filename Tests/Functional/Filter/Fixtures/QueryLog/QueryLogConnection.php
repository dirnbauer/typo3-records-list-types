<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class QueryLogConnection extends AbstractConnectionMiddleware
{
    public function prepare(string $sql): Statement
    {
        return new QueryLogStatement(parent::prepare($sql), $sql);
    }

    public function query(string $sql): Result
    {
        $index = QueryLog::record($sql);

        return new QueryLogResult(parent::query($sql), $index);
    }

    public function exec(string $sql): int|string
    {
        QueryLog::record($sql);

        return parent::exec($sql);
    }
}
