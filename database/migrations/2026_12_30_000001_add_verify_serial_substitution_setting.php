<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verify at the scan station can record a free serial it scanned on the
 * order line (organization setting scanning.verify_serial_substitution, see
 * ScanningSettings). That is the first time Verify writes to core, so every
 * organization that exists now gets the setting stored off and keeps a
 * Verify that changes nothing until someone turns it on. Organizations
 * created later store nothing and get it on. A value already stored is kept.
 *
 * The JSON is read and written in PHP, so it runs the same on SQLite, MySQL
 * and PostgreSQL.
 */
return new class extends Migration
{
    private const KEY = 'scanning';

    private const SETTING = 'verify_serial_substitution';

    public function up(): void
    {
        DB::table('organizations')->select(['id', 'settings'])->chunkById(200, function ($organizations) {
            foreach ($organizations as $organization) {
                $settings = $this->decode($organization->settings);

                if (array_key_exists(self::SETTING, (array) ($settings[self::KEY] ?? []))) {
                    continue;
                }

                $settings[self::KEY] = [...(array) ($settings[self::KEY] ?? []), self::SETTING => false];
                DB::table('organizations')->where('id', $organization->id)->update(['settings' => json_encode($settings)]);
            }
        });
    }

    public function down(): void
    {
        DB::table('organizations')->select(['id', 'settings'])->chunkById(200, function ($organizations) {
            foreach ($organizations as $organization) {
                $settings = $this->decode($organization->settings);
                $scanning = (array) ($settings[self::KEY] ?? []);

                if (! array_key_exists(self::SETTING, $scanning)) {
                    continue;
                }

                unset($scanning[self::SETTING]);
                if ($scanning === []) {
                    unset($settings[self::KEY]);
                } else {
                    $settings[self::KEY] = $scanning;
                }

                DB::table('organizations')->where('id', $organization->id)->update([
                    'settings' => $settings === [] ? null : json_encode($settings),
                ]);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $raw): array
    {
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($settings) ? $settings : [];
    }
};
