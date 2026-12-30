<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Service;

use Escalated\Symfony\Service\AdvancedReportingService;
use Escalated\Symfony\Service\ExportService;
use PHPUnit\Framework\TestCase;

final class ExportServiceTest extends TestCase
{
    public function testACsvCellIsNeverAFormula(): void
    {
        $service = new ExportService($this->createMock(AdvancedReportingService::class));
        $csv = (new \ReflectionMethod($service, 'generateCsv'))->invoke($service, [
            ['name' => '=1+1', 'change' => -5, 'note' => '@a', 'tags' => ['a', 'b']],
            ['name' => 'Plain', 'change' => 2.5, 'note' => "\tb", 'tags' => null],
        ]);

        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), explode("\n", trim($csv)));
        self::assertSame(['name', 'change', 'note', 'tags'], $rows[0]);
        self::assertSame(["'=1+1", '-5', "'@a", '["a","b"]'], $rows[1]);
        self::assertSame(['Plain', '2.5', "'\tb", ''], $rows[2]);
    }
}
