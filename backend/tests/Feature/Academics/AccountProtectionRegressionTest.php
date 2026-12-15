<?php

namespace Tests\Feature\Academics;

use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Support\Accounts\EmailCheckBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Final security verification (AIT-021/022): account enumeration controls,
 * student account lifecycle, credential issuance and request isolation.
 */
class AccountProtectionRegressionTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    private const HEADER = "student_code,name,email,contact_phone,guardian_contact,academic_level,admitted_on\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function preview(User $actor, string $content): TestResponse
    {
        return $this->actAs($actor)->post($this->api().'/students/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('students.csv', $content),
        ]);
    }

    private function import(User $actor, string $content, ?string $key = null): TestResponse
    {
        return $this->actAs($actor)->post(
            $this->api().'/students/import',
            ['file' => UploadedFile::fake()->createWithContent('students.csv', $content)],
            ['Idempotency-Key' => $key ?? 'key-'.Str::random(20)]
        );
    }

    private function exhaust(string $key, int $used): void
    {
        RateLimiter::increment($key, 86400, $used);
    }

    // ------------------------------------------------- enumeration controls

    public function test_previews_reveal_nothing_about_accounts_outside_the_tenant(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);
        User::factory()->create(['email' => 'loner@example.test']);
        $tutor = $this->addTutor($tenant);

        $response = $this->preview($owner, self::HEADER
            .",Other Tenant,{$betaOwner->email},,,,\n"
            .",Platform,admin@example.test,,,,\n"
            .",Unaffiliated,loner@example.test,,,,\n"
            .",Fresh,fresh@example.test,,,,\n"
            .",Own Member,{$tutor->user->email},,,,\n")->assertOk();

        $rows = collect($response->json('data.rows'))->keyBy('row');

        // Outside accounts look exactly like free addresses in a preview.
        foreach ([2, 3, 4, 5] as $row) {
            $this->assertSame('valid', $rows[$row]['status'], "row {$row}");
            $this->assertSame([], $rows[$row]['errors']);
        }

        // Members of this tenant are reported: the owner already knows them.
        $this->assertSame('MEMBER_EXISTS', $rows[6]['errors'][0]['code']);

        // Previews consume no account-check budget.
        $this->assertSame(0, RateLimiter::attempts('email-checks:tenant:'.$tenant->id));
    }

    public function test_execution_refuses_outside_accounts_with_one_generic_code(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);
        User::factory()->create(['email' => 'loner@example.test', 'status' => 'disabled']);

        $response = $this->import($owner, self::HEADER
            .",Other Tenant,{$betaOwner->email},,,,\n"
            .",Platform,admin@example.test,,,,\n"
            .",Disabled,loner@example.test,,,,\n"
            .",Fresh,fresh@example.test,,,,\n")
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'IMPORT_INVALID');

        $fields = $response->json('errors.fields');
        $messages = [$fields['rows.2.email'], $fields['rows.3.email'], $fields['rows.4.email']];
        // Identical message whatever the account is.
        $this->assertCount(1, array_unique(array_map('json_encode', $messages)));
        $this->assertArrayNotHasKey('rows.5.email', $fields);
        $body = $response->getContent();
        foreach (['tenant', 'platform', 'admin', 'disabled', 'beta'] as $hint) {
            $this->assertStringNotContainsStringIgnoringCase($hint.' ', json_encode($messages));
        }
        $this->assertStringNotContainsString('Beta Tuition', $body);

        $this->assertDatabaseMissing('users', ['email' => 'fresh@example.test']);

        // The rejection is audited with counts only.
        $audit = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'student.import.rejected')->first();
        $changes = json_decode($audit->safe_changes, true);
        $this->assertSame(3, $changes['account_unavailable']);
        $this->assertStringNotContainsString('@', $audit->safe_changes);
    }

    public function test_single_registration_uses_the_same_generic_code(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);

        $this->actAs($owner)->postJson($this->api().'/students', ['name' => 'X', 'email' => 'admin@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'ACCOUNT_UNAVAILABLE');
    }

    public function test_account_checks_are_limited_per_tenant_across_all_owners(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner]);
        $this->exhaust('email-checks:tenant:'.$tenant->id, EmailCheckBudget::TENANT_DAILY - 1);

        // One check left for the whole tenant.
        $this->registerStudent($owner);

        // A second owner cannot bypass the tenant budget.
        $this->actAs($coOwner->user)->postJson($this->api().'/students', ['name' => 'Y', 'email' => 'y@example.test'])
            ->assertStatus(429)->assertJsonPath('errors.code', 'EMAIL_CHECK_LIMIT');

        // Nor through tutor account creation.
        $this->actAs($coOwner->user)->postJson($this->api().'/users', ['name' => 'T', 'email' => 't@example.test', 'role' => 'tutor'])
            ->assertStatus(429)->assertJsonPath('errors.code', 'EMAIL_CHECK_LIMIT');

        $this->import($coOwner->user, self::HEADER.",Z,z@example.test,,,,\n")
            ->assertStatus(429)->assertJsonPath('errors.code', 'EMAIL_CHECK_LIMIT');

        $this->assertDatabaseMissing('users', ['email' => 'y@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 't@example.test']);

        $limited = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'account.email_check_limit_reached')->get();
        $this->assertCount(3, $limited);
        foreach ($limited as $row) {
            $this->assertStringNotContainsString('@', $row->safe_changes);
        }

        // Previews keep working: they never check global accounts.
        $this->preview($owner, self::HEADER.",Z,z@example.test,,,,\n")->assertOk();
    }

    public function test_budget_counts_addresses_not_requests_and_per_actor(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->exhaust('email-checks:user:'.$owner->id, EmailCheckBudget::ACTOR_DAILY - 2);

        $this->import($owner, self::HEADER.",A,a@example.test,,,,\n,B,b@example.test,,,,\n,C,c@example.test,,,,\n")
            ->assertStatus(429)->assertJsonPath('errors.code', 'EMAIL_CHECK_LIMIT');

        $this->import($owner, self::HEADER.",A,a@example.test,,,,\n,B,b@example.test,,,,\n")->assertCreated();
        $this->assertSame(2, RateLimiter::attempts('email-checks:tenant:'.$tenant->id));
    }

    public function test_a_170_student_import_fits_the_budget_and_replays_free(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $content = self::HEADER;
        for ($i = 1; $i <= 170; $i++) {
            $content .= ",Student {$i},student{$i}@example.test,,,Grade 10,\n";
        }

        $this->import($owner, $content, 'initial-load-key-000001')->assertCreated()->assertJsonPath('data.import.created_count', 170);
        $this->import($owner, $content, 'initial-load-key-000001')->assertOk()->assertJsonCount(170, 'data.students');

        $this->assertSame(170, RateLimiter::attempts('email-checks:tenant:'.$tenant->id));
        $this->assertSame(170, DB::table('students')->where('tenant_id', $tenant->id)->count());
    }

    // ----------------------------------------------------- account lifecycle

    public function test_deactivation_never_disables_an_account_with_a_platform_role(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $user = $this->userOfStudent($student['public_id']);
        app(RoleAssignmentService::class)->assignPlatformRole($user, RoleCode::PlatformAdmin);

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate')
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.membership_status', 'disabled')
            ->assertJsonPath('data.account_status', 'active');

        $this->assertSame('active', $user->fresh()->status);
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/temporary-password')->assertStatus(409);
    }

    public function test_deactivation_and_reissue_end_existing_sessions(): void
    {
        config(['session.driver' => 'database']);
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $user = $this->userOfStudent($student['public_id']);
        $session = fn () => DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
        ]);

        $session();
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/temporary-password')->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());

        $session();
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate')->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_reissue_replaces_the_previous_temporary_password(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $url = $this->api().'/students/'.$student['public_id'].'/temporary-password';

        $first = $this->actAs($owner)->postJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data.temporary_password');
        $second = $this->actAs($owner)->postJson($url)->assertOk()->json('data.temporary_password');

        $this->assertNotSame($first, $second);
        $this->assertNotSame($student['temporary_password'], $first);
        $hash = $this->userOfStudent($student['public_id'])->password;
        $this->assertTrue(password_verify($second, $hash));
        $this->assertFalse(password_verify($first, $hash));

        $audits = DB::table('audit_logs')->where('action', 'student.credentials.issued')->pluck('safe_changes')->implode(' ');
        $this->assertStringNotContainsString($first, $audits);
        $this->assertStringNotContainsString($second, $audits);
    }

    // ---------------------------------------------------- request isolation

    public function test_role_and_membership_changes_apply_to_the_next_request(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $member = $this->addMember($tenant, [RoleCode::Tutor, RoleCode::TenantOwner]);
        $class = $this->createClass($owner, $this->createSubject($owner));

        // Owner rights first, in the same application instance.
        $this->actAs($member->user)->getJson($this->api().'/classes/'.$class)->assertOk();

        $this->actAs($owner)->deleteJson($this->api().'/users/'.$member->public_id.'/roles/tenant_owner')->assertOk();
        $this->actAs($member->user)->getJson($this->api().'/classes/'.$class)->assertNotFound();
        $this->actAs($member->user)->postJson($this->api().'/subjects', ['code' => 'X', 'name' => 'X'])->assertForbidden();

        $this->actAs($owner)->deleteJson($this->api().'/users/'.$member->public_id.'/roles/tutor')->assertStatus(409);
        $this->actAs($owner)->postJson($this->api().'/users/'.$member->public_id.'/disable')->assertOk();
        $this->actAs($member->user)->getJson($this->api().'/classes')->assertNotFound();
    }

    public function test_permission_state_does_not_leak_between_users_or_tenants(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $tutor = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $this->createClass($owner, $subject);
        $this->createClass($owner, $subject);

        // Alternate users and tenants within one application instance.
        for ($i = 0; $i < 2; $i++) {
            $this->actAs($owner)->getJson($this->api().'/classes')->assertOk()->assertJsonCount(2, 'data');
            $this->actAs($tutor->user)->getJson($this->api().'/classes')->assertOk()->assertJsonCount(0, 'data');
            $this->actAs($betaOwner)->getJson($this->api('beta-tuition').'/classes')->assertOk()->assertJsonCount(0, 'data');
            $this->actAs($tutor->user)->postJson($this->api().'/subjects', ['code' => 'L'.$i, 'name' => 'Leak'])->assertForbidden();
        }
    }
}
