<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Inventoros\Plugins\CsvImportExport\Support\CellSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CellSafetyTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function exports(): array
    {
        return [
            'formula' => ['=1+1', "'=1+1"],
            'plus formula' => ['+cmd|\' /C calc\'!A0', "'+cmd|' /C calc'!A0"],
            'at sign' => ['@SUM(A1)', "'@SUM(A1)"],
            'tab' => ["\tx", "'\tx"],
            'negative number' => ['-12.50', '-12.50'],
            'plain text' => ['Widget', 'Widget'],
            'integer' => [5, 5],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('exports')]
    public function test_export_cells_are_neutralised(mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, CellSafety::neutralise($value));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function imports(): array
    {
        return [
            'formula' => ['=HYPERLINK("x")', 'HYPERLINK("x")'],
            'several' => ['+-=@cmd', 'cmd'],
            'phone keeps its plus' => ['+1 555 0100', '+1 555 0100'],
            'negative keeps its sign' => ['-12', '-12'],
            'exported text marker' => ["'+1 (555) 0100", '+1 (555) 0100'],
            'exported formula stays defused' => ["'=1+1", '1+1'],
            'plain' => ['  Widget ', 'Widget'],
        ];
    }

    #[DataProvider('imports')]
    public function test_import_cells_never_keep_a_formula(string $value, string $expected): void
    {
        $this->assertSame($expected, CellSafety::sanitiseText($value));
    }
}
