<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

/**
 * Command barcodes: printed codes that drive the station without a keyboard.
 *
 *   CMD:CONFIRM          commit the pending scan (same as Enter)
 *   CMD:CANCEL           drop the pending scan (never the session)
 *   CMD:UNDO             undo the last scan of the session, where safe
 *   CMD:DONE             finish the session (hand picks to a shipment, close a verification)
 *   CMD:ABANDON          discard an open pick, verify or count session; scan it twice
 *   CMD:QTY:<n>          set the quantity of the pending scan (1 to 9999)
 *   CMD:ADD / CMD:REMOVE set the direction of an adjustment
 *   CMD:RECOUNT          start the current audit line again from zero
 *   CMD:UNREADABLE       after Verify asked for a serial: verify the unit without it (needs verify_without_serial)
 *   CMD:REASON:<type>    set the adjustment type (core types)
 *   CMD:MODE:<workflow>  switch workflow
 *   CMD:HOME             back to the workflow menu
 *
 * The station parses the same grammar in the browser (resources/js/lib/scanning/commands.js),
 * so commands work instantly; the server parses them to refuse a command
 * posted where a product was expected and to print the sheet.
 */
final class Commands
{
    public const PREFIX = 'CMD:';

    public const SIMPLE = ['CONFIRM', 'CANCEL', 'UNDO', 'DONE', 'ABANDON', 'ADD', 'REMOVE', 'RECOUNT', 'UNREADABLE', 'HOME'];

    /** Core manual adjustment types (StoreStockAdjustmentRequest). */
    public const REASONS = ['manual', 'recount', 'damage', 'loss', 'return', 'correction'];

    public const WORKFLOWS = ['receive', 'identify', 'locate', 'move', 'adjust', 'pick', 'verify', 'count'];

    /** Quantities printed on the command sheet. */
    public const SHEET_QUANTITIES = [1, 2, 3, 4, 5, 6, 10, 12, 20, 24, 50, 100];

    public static function isCommand(string $code): bool
    {
        return str_starts_with(strtoupper(trim($code)), self::PREFIX);
    }

    /**
     * @return array{name: string, value: string|int|null}|null
     */
    public static function parse(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if (! str_starts_with($code, self::PREFIX)) {
            return null;
        }

        $body = substr($code, strlen(self::PREFIX));

        if (in_array($body, self::SIMPLE, true)) {
            return ['name' => strtolower($body), 'value' => null];
        }

        if (preg_match('/^QTY:(\d{1,4})$/', $body, $m) === 1 && (int) $m[1] > 0) {
            return ['name' => 'qty', 'value' => (int) $m[1]];
        }

        if (preg_match('/^REASON:([A-Z_]+)$/', $body, $m) === 1 && in_array(strtolower($m[1]), self::REASONS, true)) {
            return ['name' => 'reason', 'value' => strtolower($m[1])];
        }

        if (preg_match('/^MODE:([A-Z]+)$/', $body, $m) === 1 && in_array(strtolower($m[1]), self::WORKFLOWS, true)) {
            return ['name' => 'mode', 'value' => strtolower($m[1])];
        }

        return null;
    }

    /**
     * Every command on the printable sheet, grouped.
     *
     * @return array<string, array<int, string>>
     */
    public static function sheet(): array
    {
        return [
            'actions' => array_map(fn (string $c) => self::PREFIX.$c, ['CONFIRM', 'CANCEL', 'UNDO', 'DONE', 'ABANDON', 'HOME']),
            'quantities' => array_map(fn (int $q) => self::PREFIX.'QTY:'.$q, self::SHEET_QUANTITIES),
            'adjust' => [
                self::PREFIX.'ADD',
                self::PREFIX.'REMOVE',
                ...array_map(fn (string $r) => self::PREFIX.'REASON:'.strtoupper($r), self::REASONS),
            ],
            'count' => [self::PREFIX.'RECOUNT'],
            'verify' => [self::PREFIX.'UNREADABLE'],
            'modes' => array_map(fn (string $w) => self::PREFIX.'MODE:'.strtoupper($w), self::WORKFLOWS),
        ];
    }
}
