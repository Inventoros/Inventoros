<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Fails on purpose: this branch exists only to show that a release is not
 * published from a commit whose tests fail. It is never merged.
 */
final class ReleaseGateCheckTest extends TestCase
{
    public function test_this_commit_must_not_be_released(): void
    {
        $this->fail('Deliberate failure for the release gate check.');
    }
}
