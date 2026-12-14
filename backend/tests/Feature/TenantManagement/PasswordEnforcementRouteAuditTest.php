<?php

namespace Tests\Feature\TenantManagement;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class PasswordEnforcementRouteAuditTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    /** Authenticated routes intentionally reachable while a password change is pending. */
    private const ALLOWED_WITHOUT_CURRENT_PASSWORD = [
        'GET api/v1/auth/me',
        'POST api/v1/auth/logout',
        'PUT api/v1/auth/password',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    public function test_every_authenticated_api_route_enforces_the_password_change_requirement(): void
    {
        $authenticated = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/'))
            ->filter(fn (Route $route) => in_array('auth:sanctum', $route->gatherMiddleware(), true));

        $this->assertNotEmpty($authenticated);

        $exempt = [];

        foreach ($authenticated as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = "{$method} {$route->uri()}";

                if (in_array('auth.password-current', $route->gatherMiddleware(), true)) {
                    continue;
                }

                $exempt[] = $key;
            }
        }

        sort($exempt);
        $expected = self::ALLOWED_WITHOUT_CURRENT_PASSWORD;
        sort($expected);

        $this->assertSame($expected, $exempt, 'Only session inspection, logout and password change may skip auth.password-current.');
    }

    public function test_a_requirement_imposed_on_an_existing_session_takes_effect_immediately(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->getJson('/api/v1/tenants/alpha-tuition/users')->assertOk();

        // The session still holds the user as loaded before the flag was set.
        $stale = $owner->fresh();
        DB::table('users')->where('id', $owner->id)->update(['must_change_password' => true]);

        $this->actAs($stale)->getJson('/api/v1/tenants/alpha-tuition/users')
            ->assertForbidden()
            ->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_disabled_accounts_cannot_change_passwords_through_a_stale_session(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $stale = $user->fresh();
        DB::table('users')->where('id', $user->id)->update(['status' => 'disabled']);

        $this->actAs($stale)->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword4567',
            'password_confirmation' => 'NewPassword4567',
        ])->assertUnauthorized();

        $this->assertTrue(Hash::check('OldPassword123', $user->fresh()->password));
    }

    public function test_password_change_rotates_session_id_and_csrf_token(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $this->actAs($user);

        $session = $this->app['session.store'];
        $session->start();
        $idBefore = $session->getId();
        $tokenBefore = $session->token();

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword4567',
            'password_confirmation' => 'NewPassword4567',
        ])->assertOk();

        $this->assertNotSame($idBefore, $session->getId());
        $this->assertNotSame($tokenBefore, $session->token());
    }

    public function test_a_stale_current_password_cannot_win_a_concurrent_change(): void
    {
        // Request B was authenticated with the user as loaded before request A
        // changed the password. B's validation sees the old hash; the locked
        // re-check against the database must refuse it.
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $stale = $user->fresh();

        DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('ChangedByA1234')]);

        $this->actAs($stale)->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'ChosenByB56789',
            'password_confirmation' => 'ChosenByB56789',
        ])->assertUnprocessable()->assertJsonStructure(['errors' => ['fields' => ['current_password']]]);

        $this->assertTrue(Hash::check('ChangedByA1234', $user->fresh()->password));
    }

    public function test_account_email_uniqueness_is_case_insensitive_in_the_database(): void
    {
        User::factory()->create(['email' => 'person@example.test']);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('users')->insert([
            'public_id' => '01KCAAAAAAAAAAAAAAAAAAAAAA',
            'name' => 'Race',
            'email' => 'PERSON@example.test',
            'password' => Hash::make('x'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
