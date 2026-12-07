<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Event;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ServerRequest;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;

final class ModifyRecordViewVariablesEventTest extends TestCase
{
    #[Test]
    public function gettersExposeInitialContextAndVariables(): void
    {
        $request = new ServerRequest('https://example.test/typo3/module/content/records');
        $variables = ['pageId' => 42, 'viewMode' => 'canvas'];

        $event = new ModifyRecordViewVariablesEvent('canvas', 42, 'tt_content', $request, $variables);

        self::assertSame('canvas', $event->getViewMode());
        self::assertSame(42, $event->getPageId());
        self::assertSame('tt_content', $event->getTable());
        self::assertSame($request, $event->getRequest());
        self::assertSame($variables, $event->getVariables());
        self::assertTrue($event->hasVariable('pageId'));
        self::assertSame(42, $event->getVariable('pageId'));
        self::assertFalse($event->hasVariable('missing'));
        self::assertNull($event->getVariable('missing'));
    }

    #[Test]
    public function listenersCanSetRemoveAndReplaceVariables(): void
    {
        $request = new ServerRequest('https://example.test/typo3/module/content/records');
        $event = new ModifyRecordViewVariablesEvent('grid', 10, '', $request, ['existing' => 'initial']);

        $event->setVariable('added', ['key' => 'value']);
        self::assertTrue($event->hasVariable('added'));
        self::assertSame(['key' => 'value'], $event->getVariable('added'));

        $event->setVariable('nullable', null);
        self::assertTrue($event->hasVariable('nullable'));
        self::assertNull($event->getVariable('nullable'));

        $event->removeVariable('existing');
        self::assertFalse($event->hasVariable('existing'));

        $event->setVariables(['replaced' => true]);
        self::assertSame(['replaced' => true], $event->getVariables());
    }
}
