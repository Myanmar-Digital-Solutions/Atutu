<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuiteWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_open_a_workspace_and_sees_the_suite_apps(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $created = $this->postJson('/api/v1/suite/workspaces', [
            'name' => 'Shwe Swan Trading',
            'category' => 'wholesale',
            'fiscal_month_start' => 4,
        ]);

        $created->assertCreated()->assertJsonPath('data.workspace.name', 'Shwe Swan Trading');

        $home = $this->getJson('/api/v1/suite')->assertOk();

        $home->assertJsonPath('data.workspace.role', SuiteMember::ROLE_OWNER);
        $home->assertJsonPath('data.workspace.is_owner', true);
        $home->assertJsonPath('data.workspace.fiscal_month_start', 4);

        $apps = collect($home->json('data.apps'));
        $this->assertSame(SuiteApps::slugs(), $apps->pluck('key')->all());
        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['can_manage']);
        $this->assertSame('/api/v1/suite/crm', $apps->firstWhere('key', SuiteApps::CRM)['api_prefix']);
    }

    public function test_a_workspace_opens_its_books_in_the_price_currency(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $workspace = $this->postJson('/api/v1/suite/workspaces', ['name' => 'Kyat Trader'])
            ->assertCreated()
            ->json('data.workspace');

        // A workspace sells in the market price currency; only the wallet the
        // money lands in is ATT, so the two are never the same field.
        $this->assertSame(strtoupper((string) config('atutu.suite.currency')), $workspace['currency']);
    }

    public function test_the_owner_can_move_the_workspace_to_another_main_currency(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->patchJson('/api/v1/suite/workspace', ['currency' => 'MMK'])
            ->assertOk()
            ->assertJsonPath('data.workspace.currency', 'MMK');

        // Books take the currency of the workspace they belong to, not the
        // platform default, so the ledger the owner just relabelled agrees.
        $this->getJson('/api/v1/suite/accounting')
            ->assertOk()
            ->assertJsonPath('data.workspace.currency', 'MMK');

        $this->assertFieldError(
            $this->patchJson('/api/v1/suite/workspace', ['currency' => 'kyat']),
            'currency',
        );

        $this->assertSame('MMK', $workspace->fresh()->currencyCode());
    }

    public function test_a_viewer_reads_the_workspace_but_cannot_staff_it(): void
    {
        [$workspace, $owner, $colleague] = $this->workspace();

        Sanctum::actingAs($colleague);

        $this->patchJson('/api/v1/suite/members/'.$this->seatId($workspace, $colleague), [
            'role' => SuiteMember::ROLE_ADMIN,
        ])->assertStatus(422);

        $this->postJson('/api/v1/suite/members', [
            'phone' => $owner->phone,
            'role' => SuiteMember::ROLE_AGENT,
        ])->assertStatus(422);
    }

    public function test_an_admin_seats_a_customer_by_their_sign_in_phone(): void
    {
        [$workspace, $owner] = $this->workspace();

        $accountant = User::factory()->create(['phone' => '09790000111']);

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/suite/members', [
            'phone' => '09 7900 00111',
            'role' => SuiteMember::ROLE_AGENT,
            'job_title' => 'Accountant',
        ])->assertCreated()->assertJsonPath('data.member.role', SuiteMember::ROLE_AGENT);

        $this->assertDatabaseHas('suite_members', [
            'workspace_id' => $workspace->id,
            'user_id' => $accountant->id,
            'role' => SuiteMember::ROLE_AGENT,
        ]);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $accountant->id)
            ->where('type', 'suite.workspace')
            ->count());
    }

    public function test_an_unknown_contact_is_not_seated(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->assertFieldError(
            $this->postJson('/api/v1/suite/members', [
                'phone' => '09000000999',
                'role' => SuiteMember::ROLE_AGENT,
            ]),
            'phone',
        );
    }

    public function test_the_plan_only_pays_for_the_seats_it_covers(): void
    {
        [$workspace, $owner] = $this->workspace();
        config(['atutu.suite.free_seats' => 3]);

        Sanctum::actingAs($owner);

        $packer = User::factory()->create(['username' => 'packer-'.uniqid()]);

        $this->postJson('/api/v1/suite/members', [
            'username' => $packer->username,
            'role' => SuiteMember::ROLE_AGENT,
        ])->assertCreated();

        $fourth = User::factory()->create(['username' => 'packer-'.uniqid()]);

        $this->assertFieldError(
            $this->postJson('/api/v1/suite/members', [
                'username' => $fourth->username,
                'role' => SuiteMember::ROLE_AGENT,
            ]),
            'username',
        );

        $this->assertSame(3, SuiteMember::query()->where('workspace_id', $workspace->id)->count());
    }

    public function test_a_workspace_the_caller_has_no_seat_in_stays_invisible(): void
    {
        [$workspace] = $this->workspace();
        $stranger = User::factory()->create();

        Sanctum::actingAs($stranger);

        $this->getJson('/api/v1/suite?workspace_id='.$workspace->id)->assertForbidden();
        $this->getJson('/api/v1/suite/members')->assertForbidden();

        // With no seat at all the launcher still answers, and offers to start one.
        $this->getJson('/api/v1/suite')
            ->assertOk()
            ->assertJsonPath('data.workspace', null);
    }

    public function test_one_person_can_run_two_workspaces_and_switch_between_them(): void
    {
        [$first, $owner] = $this->workspace();
        $second = SuiteWorkspace::query()->create(['name' => 'Second Co', 'slug' => 'second-co', 'owner_id' => $owner->id]);

        SuiteMember::query()->create([
            'workspace_id' => $second->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_VIEWER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($owner);

        // The owner seat wins the default, and the header moves the request.
        $this->getJson('/api/v1/suite')->assertJsonPath('data.workspace.name', 'First Co');
        $this->withHeaders(['X-Atutu-Workspace' => $second->id])
            ->getJson('/api/v1/suite')
            ->assertOk()
            ->assertJsonPath('data.workspace.name', 'Second Co');

        $this->assertCount(2, $this->getJson('/api/v1/suite/workspaces')->assertOk()->json('data'));
    }

    public function test_app_roles_narrow_what_a_seat_may_do_in_one_app(): void
    {
        [$workspace, $owner] = $this->workspace();

        $member = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($owner);

        $this->patchJson('/api/v1/suite/members/'.$member->id, [
            'app_roles' => [SuiteApps::BOOKS => SuiteMember::ROLE_MANAGER],
        ])->assertOk()->assertJsonPath('data.member.app_roles.accounting', SuiteMember::ROLE_MANAGER);

        $actor = app(WorkspaceService::class)->memberFor($workspace, $member->user);

        $this->assertTrue($actor->canInApp(SuiteApps::BOOKS, SuiteApps::manageRole(SuiteApps::BOOKS)));
        $this->assertFalse($actor->canInApp(SuiteApps::CRM, SuiteApps::manageRole(SuiteApps::CRM)));
    }

    public function test_an_owner_cannot_be_removed_or_demoted_and_leaving_needs_a_handover(): void
    {
        [$workspace, $owner] = $this->workspace();
        $ownerSeat = app(WorkspaceService::class)->memberFor($workspace, $owner);

        Sanctum::actingAs($owner);

        $this->deleteJson('/api/v1/suite/members/'.$ownerSeat->id)->assertStatus(422);
        $this->postJson('/api/v1/suite/leave')->assertStatus(422);

        $colleague = $this->seat($workspace, SuiteMember::ROLE_VIEWER);

        $this->postJson('/api/v1/suite/transfer', ['user_id' => $colleague->user_id])
            ->assertOk()
            ->assertJsonPath('data.member.role', SuiteMember::ROLE_OWNER);

        $this->assertDatabaseHas('suite_members', [
            'id' => $ownerSeat->id,
            'role' => SuiteMember::ROLE_ADMIN,
        ]);
        $this->assertDatabaseHas('suite_workspaces', [
            'id' => $workspace->id,
            'owner_id' => $colleague->user_id,
        ]);
    }

    public function test_membership_is_the_only_way_into_a_workspace_record(): void
    {
        [$workspace, $owner] = $this->workspace();
        $other = SuiteWorkspace::query()->create(['name' => 'Rival Co', 'slug' => 'rival-co']);

        Sanctum::actingAs($owner);

        // A forged header naming somebody else's workspace is refused, not served.
        $this->withHeaders(['X-Atutu-Workspace' => $other->id])
            ->getJson('/api/v1/suite')
            ->assertForbidden();
    }

    /**
     * A PATCH says only what changed: a key sent blank clears that column, a key
     * not sent leaves the stored value alone. Dropping nulls before the fill made
     * a phone number or website impossible to remove.
     */
    public function test_partial_update_clears_a_blank_field_and_keeps_an_omitted_one(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->patchJson('/api/v1/suite/workspace', [
            'phone' => '09-1234-5678',
            'website' => 'https://atutu.example',
            'description' => 'A shop that sells leads a phone call.',
        ])->assertOk();

        $this->assertSame('09-1234-5678', $workspace->fresh()->phone);

        $this->patchJson('/api/v1/suite/workspace', [
            'phone' => null,
            'website' => '',
        ])->assertOk();

        $fresh = $workspace->fresh();

        $this->assertNull($fresh->phone);
        $this->assertNull($fresh->website);
        $this->assertSame('A shop that sells leads a phone call.', $fresh->description);

        // The columns the schema will not hold null for are not emptied by a blank
        // submission: the timezone keeps what the payroll dates are read in.
        $this->patchJson('/api/v1/suite/workspace', ['timezone' => ''])
            ->assertOk();

        $again = $workspace->fresh();

        $this->assertSame($workspace->timezone, $again->timezone);
        $this->assertSame($workspace->category, $again->category);
        $this->assertSame($workspace->name, $again->name);
        $this->assertNull($again->phone, 'An omitted field is left alone, but a cleared one stays cleared.');
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler
     * that returns its own 422 nests them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'owner-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'first-co-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        $colleague = User::factory()->create(['phone' => '0979111'.random_int(10000, 99999)]);
        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $colleague->id,
            'role' => SuiteMember::ROLE_VIEWER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner, $colleague];
    }

    private function seat(SuiteWorkspace $workspace, string $role, ?User $user = null): SuiteMember
    {
        $user ??= User::factory()->create(['phone' => '0979'.random_int(1000000, 9999999)]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function seatId(SuiteWorkspace $workspace, User $user): int
    {
        return (int) SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->value('id');
    }
}
