<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Domains\Organizations\Rules\OrganizationMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationMemberRuleTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    public function test_someone_outside_the_organization_is_refused_in_the_users_language(): void
    {
        $organization = $this->organization('Client');
        $outsider = $this->homeUser($this->organization('Elsewhere'), 'member', 'Outsider');
        app()->setLocale('fr');

        $validator = Validator::make(['assigned_to' => $outsider->id], [
            'assigned_to' => [new OrganizationMember($organization->id)],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(
            'La personne choisie pour assigned to n’est pas membre de cette organisation.',
            $validator->errors()->first('assigned_to'),
        );
    }

    public function test_a_member_passes(): void
    {
        $organization = $this->organization('Client');
        $member = $this->homeUser($organization, 'member', 'Member');

        $this->assertTrue(Validator::make(['assigned_to' => $member->id], [
            'assigned_to' => [new OrganizationMember($organization->id)],
        ])->passes());
    }
}
