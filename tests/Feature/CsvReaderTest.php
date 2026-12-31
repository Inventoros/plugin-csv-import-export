<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Inventoros\Plugins\CsvImportExport\Support\SpreadsheetReader;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    public function test_an_excel_separator_directive_is_not_imported_as_the_header(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-reader-');
        $target = tempnam(sys_get_temp_dir(), 'csv-copy-');
        try {
            file_put_contents($path, "\xEF\xBB\xBFsep=;\r\nCode;Name\r\n001;Acme\r\n");
            $this->assertSame(['Code', 'Name'], SpreadsheetReader::preview($path, 'csv')['headers']);
            $this->assertSame(1, SpreadsheetReader::toWorkingCopy($path, 'csv', $target));
            $this->assertSame([2 => ['001', 'Acme']], iterator_to_array(SpreadsheetReader::rows($target)));
        } finally {
            unlink($path);
            unlink($target);
        }
    }

    public function test_separator_detection_skips_leading_blank_lines(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-reader-');
        try {
            file_put_contents($path, "\r\n\r\nCode;Name\r\n001;Acme\r\n");
            $preview = SpreadsheetReader::preview($path, 'csv');
            $this->assertSame(['Code', 'Name'], $preview['headers']);
            $this->assertSame([['001', 'Acme']], $preview['rows']);
        } finally {
            unlink($path);
        }
    }

    public function test_a_bom_before_a_quoted_header_does_not_break_csv_enclosures(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-reader-');
        try {
            file_put_contents($path, "\xEF\xBB\xBF\"Vendor, ID\",Name\n123,Acme\n");
            $preview = SpreadsheetReader::preview($path, 'csv');
            $this->assertSame(['Vendor, ID', 'Name'], $preview['headers']);
            $this->assertSame([['123', 'Acme']], $preview['rows']);
        } finally {
            unlink($path);
        }
    }
}
