<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Doctrine driver middleware that reports every executed statement to QueryLog.
 */
final class QueryLogMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new QueryLogDriver($driver);
    }
}
