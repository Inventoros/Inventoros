<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Domains\Organizations\Models\OrganizationMembership;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * Two administrators demoting or removing each other at the same moment must
 * not both pass the last-administrator check. Every such change locks the
 * organization row first, then checks and writes inside that one
 * transaction, so the second request waits and then sees the first change.
 */
final class LastAdministratorLockTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    /** @var list<array{0: string, 1: int, 2: string}> */
    private array $log = [];

    private int $baseLevel = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
    }

    public function test_deleting_an_administrator_checks_and_deletes_inside_the_organization_lock(): void
    {
        $org = $this->organization('Client');
        $owner = $this->homeUser($org, 'admin', 'Owner');
        $other = $this->homeUser($org, 'admin', 'Other');

        $this->actingAs($owner);
        $this->record(fn () => $this->delete(route('users.destroy', $other))->assertSessionHasNoErrors());

        $this->assertNull(User::find($other->id));
        $this->assertCheckedAndWrittenUnderLock('/^delete from users /');
    }

    public function test_demoting_an_administrator_checks_and_updates_inside_the_organization_lock(): void
    {
        $org = $this->organization('Client');
        $owner = $this->homeUser($org, 'admin', 'Owner');
        $other = $this->homeUser($org, 'admin', 'Other');

        $this->actingAs($owner);
        $this->record(fn () => $this->put(route('users.update', $other), [
            'name' => $other->name,
            'email' => $other->email,
            'role' => 'member',
        ])->assertSessionHasNoErrors());

        $this->assertSame('member', $other->fresh()->role);
        $this->assertCheckedAndWrittenUnderLock('/^update users set /');
    }

    public function test_an_administrator_deleting_their_own_account_is_checked_inside_the_organization_lock(): void
    {
        $org = $this->organization('Client');
        $owner = $this->homeUser($org, 'admin', 'Owner');
        $this->homeUser($org, 'admin', 'Other');

        $this->actingAs($owner);
        $this->record(fn () => $this->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors());

        $this->assertNull(User::find($owner->id));
        $this->assertCheckedAndWrittenUnderLock('/^delete from users /');
    }

    public function test_demoting_an_added_administrator_locks_the_organization_before_its_membership(): void
    {
        $client = $this->organization('Client');
        $operator = $this->organization('Operator');
        $this->homeUser($client, 'admin', 'Owner');
        $consultant = $this->homeUser($operator, 'admin', 'Consultant');
        $this->addMember($client, $consultant, 'admin');

        $this->record(fn () => app(OrganizationMembershipService::class)->changeRole($client, $consultant, 'member'));

        $this->assertCheckedAndWrittenUnderLock('/^update organization_user set /');
        // The organization is locked before the membership row, the same
        // order member management uses, so the two never deadlock.
        $lock = $this->indexOf(fn ($e) => $e[0] === 'query' && $this->isOrganizationLock($e[2]));
        $membership = $this->indexOf(fn ($e) => $e[0] === 'query' && preg_match('/^select \* from organization_user /', $e[2]) === 1);
        $this->assertLessThan($membership, $lock);
    }

    public function test_an_organization_the_user_is_made_administrator_of_while_locking_is_locked_too(): void
    {
        $org = $this->organization('Client');
        $other = $this->organization('Other');
        $owner = $this->homeUser($org, 'admin', 'Owner');
        $target = $this->homeUser($org, 'admin', 'Target');
        $this->homeUser($other, 'admin', 'Keeper');
        $this->addMember($other, $owner, 'admin');

        // Another request makes the target an administrator of the other
        // organization right after the first lock is taken.
        $locked = [];
        $granted = false;
        DB::listen(function (QueryExecuted $query) use (&$locked, &$granted, $other, $target): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if (! $this->isOrganizationLock($sql)) {
                return;
            }
            preg_match('/ in \(([^)]*)\)/', $sql, $in);
            $ids = array_merge($query->bindings, preg_split('/\s*,\s*/', $in[1] ?? ''));
            array_push($locked, ...array_map('intval', array_filter($ids, 'is_numeric')));
            if (! $granted) {
                $granted = true;
                OrganizationMembership::create(['organization_id' => $other->id, 'user_id' => $target->id, 'role' => 'admin']);
            }
        });

        $this->actingAs($owner)->delete(route('users.destroy', $target))->assertSessionHasNoErrors();

        $this->assertTrue($granted);
        $this->assertContains($other->id, $locked, 'The organization the user became an administrator of was not locked.');
    }

    private function record(callable $callback): void
    {
        $this->baseLevel = DB::transactionLevel();
        $this->log = [];
        $active = true;
        DB::listen(function (QueryExecuted $query) use (&$active): void {
            if ($active) {
                // Quotes differ by driver ("name" or `name`): compare without them.
                $this->log[] = ['query', DB::transactionLevel(), strtolower(str_replace(['"', '`'], '', $query->sql))];
            }
        });
        Event::listen(TransactionBeginning::class, function () use (&$active): void {
            if ($active) {
                $this->log[] = ['begin', DB::transactionLevel(), ''];
            }
        });
        Event::listen([TransactionCommitted::class, TransactionRolledBack::class], function () use (&$active): void {
            if ($active) {
                $this->log[] = ['end', DB::transactionLevel(), ''];
            }
        });

        try {
            $callback();
        } finally {
            $active = false;
        }
    }

    private function assertCheckedAndWrittenUnderLock(string $writePattern): void
    {
        $check = $this->indexOf(fn ($e) => $e[0] === 'query' && $this->isAdministratorCheck($e[2]));
        $this->assertNotNull($check, 'The last-administrator check did not run.');
        $level = $this->log[$check][1];
        $this->assertGreaterThan($this->baseLevel, $level, 'The last-administrator check ran outside a transaction.');

        // The transaction the check runs in, and the organization lock taken in it before the check.
        $begin = null;
        for ($i = $check - 1; $i >= 0; $i--) {
            if ($this->log[$i][0] === 'begin' && $this->log[$i][1] === $level) {
                $begin = $i;
                break;
            }
        }
        $this->assertNotNull($begin);
        $locked = false;
        for ($i = $begin + 1; $i < $check; $i++) {
            $locked = $locked || ($this->log[$i][0] === 'query' && $this->isOrganizationLock($this->log[$i][2]));
        }
        $this->assertTrue($locked, 'The organization was not locked before the last-administrator check.');

        // The write happens in the same transaction, before it ends.
        for ($i = $check + 1; $i < count($this->log); $i++) {
            [$type, $at, $sql] = $this->log[$i];
            $this->assertFalse($type === 'end' && $at < $level, 'The transaction ended between the check and the write.');
            if ($type === 'query' && preg_match($writePattern, $sql) === 1) {
                $this->assertSame($level, $at);

                return;
            }
        }
        $this->fail('The write did not run after the check.');
    }

    private function isAdministratorCheck(string $sql): bool
    {
        return str_starts_with($sql, 'select exists(select * from users ')
            && str_contains($sql, 'from organization_user where organization_id = ? and role = ?');
    }

    private function isOrganizationLock(string $sql): bool
    {
        // SQLite has no row locks and compiles lockForUpdate() to nothing;
        // every other driver must show the lock clause.
        $lock = DB::connection()->getDriverName() === 'sqlite' ? '' : ' for update';

        return preg_match('/^select \* from organizations where organizations\.id in \([^)]*\) order by id asc'.preg_quote($lock, '/').'$/', $sql) === 1;
    }

    private function indexOf(callable $match): ?int
    {
        foreach ($this->log as $i => $entry) {
            if ($match($entry)) {
                return $i;
            }
        }

        return null;
    }
}
