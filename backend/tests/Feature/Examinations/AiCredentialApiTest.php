<?php

namespace Tests\Feature\Examinations;

use App\Models\RubricExtraction;
use App\Models\TenantAiCredential;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Support\SecretValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\AiFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Tenant-specific AI credentials (phase 1: the tuition client's own Gemini
 * key). Keys are fake strings; Gemini HTTP calls are faked.
 */
class AiCredentialApiTest extends TestCase
{
    use AcademicFixtures;
    use AiFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    private const KEY_A = 'AIzaFAKEtenantAkey000000000000000000001';

    private const KEY_B = 'AIzaFAKEtenantBkey000000000000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
        ExtractMarkingSchemeJob::$backoffMs = 0;
        Http::preventStrayRequests();
        $this->useGemini();
    }

    public function test_owner_manages_a_write_only_encrypted_credential(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $base = $this->api().'/ai-settings';

        $initial = $this->actAs($owner)->getJson($base)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.credential.configured', false)
            ->assertJsonPath('data.availability.available', false)
            ->assertJsonPath('data.availability.code', 'AI_NOT_CONFIGURED')
            ->json('data');
        $this->assertContains('gemini-3.5-flash-lite', array_column($initial['models'], 'code'));

        $saved = $this->actAs($owner)->putJson($base.'/credential', ['api_key' => self::KEY_A])->assertOk();
        $saved->assertJsonPath('data.credential.configured', true)->assertJsonPath('data.credential.hint', '0001');
        $this->assertStringNotContainsString(self::KEY_A, $saved->getContent());

        // Encrypted at rest: the raw column is ciphertext that decrypts to the key.
        $raw = DB::table('tenant_ai_credentials')->value('encrypted_secret');
        $this->assertStringNotContainsString(self::KEY_A, $raw);
        $this->assertSame(self::KEY_A, Crypt::decryptString($raw));

        // Never in any API response, audit record or serialized model.
        $this->assertStringNotContainsString(self::KEY_A, $this->actAs($owner)->getJson($base)->getContent());
        $this->assertStringNotContainsString(self::KEY_A, (string) DB::table('audit_logs')->pluck('safe_changes')->implode(' '));
        $this->assertStringNotContainsString(self::KEY_A, json_encode(TenantAiCredential::query()->withoutGlobalScopes()->first()->toArray()));
        $this->assertContains('ai.credential_added', $this->auditActions($tenant));

        // Replacement revokes the previous key; one active key at a time.
        $this->actAs($owner)->putJson($base.'/credential', ['api_key' => self::KEY_B])->assertOk()->assertJsonPath('data.credential.hint', '0002');
        $this->assertSame(['revoked', 'active'], DB::table('tenant_ai_credentials')->orderBy('id')->pluck('status')->all());
        $this->assertContains('ai.credential_replaced', $this->auditActions($tenant));

        // Removal.
        $this->actAs($owner)->deleteJson($base.'/credential')->assertOk()->assertJsonPath('data.credential.configured', false);
        $this->assertSame(0, DB::table('tenant_ai_credentials')->where('status', 'active')->count());
        $this->actAs($owner)->deleteJson($base.'/credential')->assertNotFound()->assertJsonPath('errors.code', 'AI_CREDENTIAL_MISSING');
    }

    public function test_only_owners_can_view_or_change_ai_settings(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant)->user;
        $student = $this->userOfStudent($this->registerStudent($owner)['public_id']);
        [, $otherOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $base = $this->api().'/ai-settings';

        foreach ([$tutor, $student, $otherOwner] as $user) {
            $this->actAs($user)->getJson($base)->assertStatus(in_array($user, [$otherOwner], true) ? 404 : 403);
            $this->actAs($user)->putJson($base.'/credential', ['api_key' => self::KEY_A])->assertStatus(in_array($user, [$otherOwner], true) ? 404 : 403);
        }

        $this->assertSame(0, DB::table('tenant_ai_credentials')->count());
    }

    public function test_validation_and_model_selection_are_restricted(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $base = $this->api().'/ai-settings';

        $invalid = $this->actAs($owner)->putJson($base.'/credential', ['api_key' => 'bad key with spaces and <script>'])->assertUnprocessable();
        $this->assertStringNotContainsString('bad key', $invalid->getContent());

        $lock = $this->actAs($owner)->getJson($base)->json('data.lock_version');
        $this->actAs($owner)->patchJson($base, ['lock_version' => $lock, 'model_code' => 'gemini-ultra-unapproved'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'AI_MODEL_NOT_ALLOWED');

        // A catalog model removed from the allow-list cannot be chosen.
        config(['ai.gemini.allowed_models' => ['gemini-3.1-flash-lite']]);
        $this->actAs($owner)->patchJson($base, ['lock_version' => $lock, 'model_code' => 'gemini-3.5-flash-lite'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'AI_MODEL_NOT_ALLOWED');

        $this->actAs($owner)->patchJson($base, ['lock_version' => $lock, 'budget_unit' => 'USD'])
            ->assertUnprocessable();

        $this->actAs($owner)->patchJson($base, ['lock_version' => $lock, 'enabled' => true])->assertOk();
        $this->actAs($owner)->patchJson($base, ['lock_version' => $lock, 'enabled' => false])
            ->assertStatus(409)->assertJsonPath('errors.code', 'STALE_SETTINGS');
    }

    public function test_each_tenant_uses_only_its_own_key_resolved_at_execution(): void
    {
        $alpha = $this->preparedExam();
        $this->configureAi($alpha['owner'], self::KEY_A);

        [$betaTenant, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $this->configureAi($betaOwner, self::KEY_B, slug: 'beta-tuition');

        Http::fake(['*' => Http::response($this->geminiBody())]);
        $this->actAs($alpha['owner'])->postJson($this->api().'/exams/'.$alpha['exam']['public_id'].'/rubric-extractions')->assertStatus(202);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', self::KEY_A)
            && ! str_contains($request->url(), self::KEY_A));
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', self::KEY_B));

        $resolved = app(AiProviderResolver::class)->resolve($betaTenant->id);
        $this->assertSame(self::KEY_B, $resolved->apiKey()->reveal());
        $this->assertSame('tenant', $resolved->credentialSource);
        $this->assertSame('tenant', RubricExtraction::query()->withoutGlobalScopes()->value('credential_source'));
    }

    public function test_missing_or_removed_credentials_never_fall_back_to_another_key(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY_A);
        $this->actAs($p['owner'])->deleteJson($this->api().'/ai-settings/credential')->assertOk();

        // A platform key exists but is not allowed: no silent fallback.
        config(['ai.gemini.api_key' => 'AIzaFAKEplatformkey0000000000000000000']);
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')
            ->assertStatus(409)->assertJsonPath('errors.code', 'AI_CREDENTIAL_MISSING');

        // Explicit local research mode only; never in production.
        config(['ai.gemini.allow_platform_key' => true]);
        $this->assertSame('platform_research', app(AiProviderResolver::class)->resolve($p['tenant']->id)->credentialSource);

        $this->app['env'] = 'production';

        try {
            $this->expectExceptionMessage('No AI key is saved');
            app(AiProviderResolver::class)->resolve($p['tenant']->id);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_queued_jobs_and_secrets_cannot_carry_credentials(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY_A);

        $payload = serialize(new ExtractMarkingSchemeJob(1, $p['tenant']->id));
        $this->assertStringNotContainsString(self::KEY_A, $payload);
        $this->assertStringNotContainsString('AIza', $payload);

        $secret = new SecretValue(self::KEY_A);
        $this->assertSame('[redacted]', (string) $secret);
        $this->assertSame('"[redacted]"', json_encode($secret));
        $this->assertStringNotContainsString(self::KEY_A, print_r($secret, true));
        $this->expectException(\LogicException::class);
        serialize($secret);
    }

    public function test_a_credential_encrypted_with_a_lost_key_fails_closed(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY_A);
        DB::table('tenant_ai_credentials')->update(['encrypted_secret' => 'not-a-valid-ciphertext']);

        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')
            ->assertStatus(409)->assertJsonPath('errors.code', 'AI_CREDENTIAL_INVALID');
    }

    public function test_tutor_extraction_uses_the_tenant_key_without_seeing_it(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY_A);
        $tutor = $p['tutor']->user;

        $this->actAs($tutor)->getJson($this->api().'/ai-settings')->assertForbidden();

        Http::fake(['*' => Http::response($this->geminiBody())]);
        $response = $this->actAs($tutor)->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')->assertStatus(202);
        $this->assertStringNotContainsString(self::KEY_A, $response->getContent());
        $response->assertJsonPath('data.provider', 'gemini')->assertJsonPath('data.is_test_provider', false);
    }
}
