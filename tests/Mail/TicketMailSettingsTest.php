<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\TicketMailSettings;
use Escalated\Symfony\Service\SettingsService;
use PHPUnit\Framework\TestCase;

final class TicketMailSettingsTest extends TestCase
{
    /**
     * @param array<string, string> $stored
     */
    private function settings(array $stored): SettingsService
    {
        $settings = $this->createStub(SettingsService::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, ?string $default = null): ?string => $stored[$key] ?? $default);

        return $settings;
    }

    public function testBothAreOffByDefault(): void
    {
        $switches = new TicketMailSettings($this->settings([]));

        self::assertFalse($switches->agents());
        self::assertFalse($switches->requesters());
    }

    public function testTheConfigurationIsTheFallback(): void
    {
        $switches = new TicketMailSettings($this->settings([]), true, true);

        self::assertTrue($switches->agents());
        self::assertTrue($switches->requesters());
    }

    public function testAStoredSettingWins(): void
    {
        $switches = new TicketMailSettings($this->settings([
            TicketMailSettings::AGENTS => '0',
            TicketMailSettings::REQUESTERS => 'true',
        ]), true, false);

        self::assertFalse($switches->agents());
        self::assertTrue($switches->requesters());
    }

    public function testAnUnreadableStoredValueFallsBackToTheConfiguration(): void
    {
        $switches = new TicketMailSettings($this->settings([TicketMailSettings::AGENTS => 'maybe']), true);

        self::assertTrue($switches->agents());
    }

    public function testAnUnmigratedSettingsTableFallsBackToTheConfiguration(): void
    {
        $settings = $this->createStub(SettingsService::class);
        $settings->method('get')->willThrowException(new \RuntimeException('no such table'));

        self::assertTrue((new TicketMailSettings($settings, true))->agents());
    }

    public function testParse(): void
    {
        foreach ([true, 1, '1', 'true', 'On', 'yes'] as $on) {
            self::assertTrue(TicketMailSettings::parse($on));
        }
        foreach ([false, 0, '0', 'false', 'off', 'NO'] as $off) {
            self::assertFalse(TicketMailSettings::parse($off));
        }
        foreach (['maybe', null, [], 1.5] as $other) {
            self::assertNull(TicketMailSettings::parse($other));
        }
    }
}
