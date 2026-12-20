<?php

declare(strict_types=1);

namespace Tests\Unit\Scanning;

use App\Domains\Scanning\Support\Commands;
use PHPUnit\Framework\TestCase;

final class CommandsTest extends TestCase
{
    public function test_is_command_recognises_the_prefix_in_any_case(): void
    {
        $this->assertTrue(Commands::isCommand('CMD:CONFIRM'));
        $this->assertTrue(Commands::isCommand('  cmd:confirm '));
        $this->assertFalse(Commands::isCommand('012345678905'));
    }

    public function test_simple_commands_parse_to_their_name(): void
    {
        $this->assertSame(['name' => 'confirm', 'value' => null], Commands::parse('CMD:CONFIRM'));
        $this->assertSame(['name' => 'undo', 'value' => null], Commands::parse('cmd:undo'));
    }

    public function test_quantity_command_carries_the_quantity(): void
    {
        $this->assertSame(['name' => 'qty', 'value' => 12], Commands::parse('CMD:QTY:12'));
        $this->assertNull(Commands::parse('CMD:QTY:0'));
        $this->assertNull(Commands::parse('CMD:QTY:10000'));
    }

    public function test_mode_command_carries_the_workflow(): void
    {
        $this->assertSame(['name' => 'mode', 'value' => 'pick'], Commands::parse('CMD:MODE:PICK'));
        $this->assertNull(Commands::parse('CMD:MODE:FLY'));
    }

    public function test_reason_command_carries_the_adjustment_type(): void
    {
        $this->assertSame(['name' => 'reason', 'value' => 'damage'], Commands::parse('CMD:REASON:DAMAGE'));
        $this->assertNull(Commands::parse('CMD:REASON:BOGUS'));
    }

    public function test_unknown_command_and_plain_codes_return_null(): void
    {
        $this->assertNull(Commands::parse('CMD:NOPE'));
        $this->assertNull(Commands::parse('012345678905'));
    }
}
