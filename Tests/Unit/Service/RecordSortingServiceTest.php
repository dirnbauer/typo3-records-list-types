<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;

final class RecordSortingServiceTest extends TestCase
{
    #[Test]
    public function getWorkspaceRecordIdentityUsesLiveUidForVersionedRows(): void
    {
        $identity = $this->createSubject()->getWorkspaceRecordIdentity([
            'uid' => 42,
            't3ver_oid' => 7,
        ], 42);

        self::assertSame('7', $identity);
    }

    #[Test]
    public function getWorkspaceRecordIdentityFallsBackToEffectiveUidForLiveRows(): void
    {
        $identity = $this->createSubject()->getWorkspaceRecordIdentity([
            'uid' => 42,
            't3ver_oid' => 0,
        ], 42);

        self::assertSame('42', $identity);
    }

    private function createSubject(): RecordSortingService
    {
        return new RecordSortingService();
    }
}
