<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Inventoros\Plugins\CsvImportExport\Services\Mapping;
use PHPUnit\Framework\TestCase;

final class MappingTest extends TestCase
{
    public function test_templates_distinguish_non_latin_headers_in_any_order(): void
    {
        $template = Mapping::toTemplate(['code' => 0, 'name' => 1, 'phone' => 2], ['编号', '名称', 'Телефон']);

        $this->assertSame(['code' => 2, 'name' => 0, 'phone' => 1], Mapping::fromTemplate($template, ['名称', 'ТЕЛЕФОН', '编号']));
        $this->assertSame([], Mapping::fromTemplate($template, ['地址']));
    }
}
