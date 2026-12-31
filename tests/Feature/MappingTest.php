<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Inventoros\Plugins\CsvImportExport\Entities\CustomersEntity;
use Inventoros\Plugins\CsvImportExport\Services\Mapping;
use PHPUnit\Framework\TestCase;

final class MappingTest extends TestCase
{
    public function test_only_integer_column_positions_survive_cleaning(): void
    {
        $mapping = Mapping::clean(new CustomersEntity, [
            'code' => '0', 'email' => 1, 'phone' => '1e0',
            'name' => 0.25, 'billing_city' => '-0.5', 'notes' => '2',
        ], ['ID', 'Email']);

        $this->assertSame(['code' => 0, 'email' => 1], $mapping);
    }

    public function test_a_template_prefers_an_exact_header_and_skips_ambiguous_matches(): void
    {
        $template = ['code' => 'Item ID', 'name' => 'Name', 'email' => 'E mail', 'phone' => '+'];
        $headers = ['Item-ID', 'Item ID', 'Name', 'Name', 'e_mail', 'E-MAIL', '-'];

        $this->assertSame(['code' => 1], Mapping::fromTemplate($template, $headers));
        $this->assertSame(['email' => 0], Mapping::fromTemplate($template, ['E-MAIL']));
    }

    public function test_templates_distinguish_non_latin_headers_in_any_order(): void
    {
        $template = Mapping::toTemplate(['code' => 0, 'name' => 1, 'phone' => 2], ['编号', '名称', 'Телефон']);

        $this->assertSame(['code' => 2, 'name' => 0, 'phone' => 1], Mapping::fromTemplate($template, ['名称', 'ТЕЛЕФОН', '编号']));
        $this->assertSame([], Mapping::fromTemplate($template, ['地址']));
    }
}
