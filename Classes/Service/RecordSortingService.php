<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

final readonly class RecordSortingService
{
    /**
     * Return a stable workspace identity for a row after overlay.
     *
     * Versioned records point back to the live row via t3ver_oid; live rows and
     * new workspace-only records fall back to their own effective uid.
     *
     * @param array<string, mixed> $row
     */
    public function getWorkspaceRecordIdentity(array $row, int $fallbackUid): string
    {
        $liveUidRaw = $row['t3ver_oid'] ?? 0;
        $liveUid = is_numeric($liveUidRaw) ? (int)$liveUidRaw : 0;
        return (string)($liveUid > 0 ? $liveUid : $fallbackUid);
    }
}
