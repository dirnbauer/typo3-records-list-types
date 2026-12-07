<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service\Canvas;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasConfigurationService;

final class CanvasConfigurationServiceTest extends TestCase
{
    #[Test]
    public function defaultsAreAppliedWhenTsConfigIsEmpty(): void
    {
        $config = (new CanvasConfigurationService())->resolveFromPageTsConfig([]);

        self::assertSame([
            'relationsMode' => CanvasConfigurationService::RELATIONS_SELECTED,
            'persistLayout' => true,
            'disableSingleTableView' => false,
        ], $config);
    }

    #[Test]
    #[DataProvider('relationsModeProvider')]
    public function relationsModeIsValidatedWithSelectedFallback(mixed $configured, string $expected): void
    {
        $tsConfig = [
            'mod.' => [
                'web_list.' => [
                    'canvasView.' => [
                        'relations' => $configured,
                    ],
                ],
            ],
        ];

        $config = (new CanvasConfigurationService())->resolveFromPageTsConfig($tsConfig);

        self::assertSame($expected, $config['relationsMode']);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function relationsModeProvider(): iterable
    {
        yield 'off' => ['off', 'off'];
        yield 'selected' => ['selected', 'selected'];
        yield 'all' => ['all', 'all'];
        yield 'uppercase and whitespace normalized' => [' ALL ', 'all'];
        yield 'empty falls back to selected' => ['', 'selected'];
        yield 'unknown falls back to selected' => ['everything', 'selected'];
        yield 'null falls back to selected' => [null, 'selected'];
        yield 'array falls back to selected' => [['all'], 'selected'];
    }

    #[Test]
    #[DataProvider('booleanSettingProvider')]
    public function persistLayoutParsesBooleanValues(mixed $configured, bool $expected): void
    {
        $tsConfig = [
            'mod.' => [
                'web_list.' => [
                    'canvasView.' => [
                        'persistLayout' => $configured,
                    ],
                ],
            ],
        ];

        $config = (new CanvasConfigurationService())->resolveFromPageTsConfig($tsConfig);

        self::assertSame($expected, $config['persistLayout']);
    }

    #[Test]
    #[DataProvider('booleanSettingProvider')]
    public function disableSingleTableViewParsesBooleanValues(mixed $configured, bool $expected): void
    {
        $tsConfig = [
            'mod.' => [
                'web_list.' => [
                    'disableSingleTableView' => $configured,
                ],
            ],
        ];

        $config = (new CanvasConfigurationService())->resolveFromPageTsConfig($tsConfig);

        self::assertSame($expected, $config['disableSingleTableView']);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleanSettingProvider(): iterable
    {
        yield 'string 1' => ['1', true];
        yield 'int 1' => [1, true];
        yield 'bool true' => [true, true];
        yield 'string true' => ['true', true];
        yield 'string 0' => ['0', false];
        yield 'int 0' => [0, false];
        yield 'bool false' => [false, false];
        yield 'string false' => ['false', false];
        yield 'string off' => ['off', false];
        yield 'string no' => ['no', false];
        yield 'empty string' => ['', false];
    }
}
