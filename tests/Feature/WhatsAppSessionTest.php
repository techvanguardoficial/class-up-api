<?php

namespace Tests\Feature;

use App\Models\WhatsAppInstance;
use App\Services\WahaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class WhatsAppSessionTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    private const WAHA_URL = 'http://waha.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.waha.url' => self::WAHA_URL,
            'services.waha.key' => 'chave-de-teste',
            'services.waha.webhook_url' => 'https://api.exemplo.com/api/v1/webhooks/waha',
            'services.waha.webhook_events' => 'session.status,message',
            'services.waha.webhook_hmac_key' => null,
        ]);
    }

    private function sessionFor($school, string $status = WahaService::STATUS_WORKING): WhatsAppInstance
    {
        return WhatsAppInstance::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'session_name' => 'school-' . $school->id . '-principal',
            'status' => $status,
            'engine' => 'WEBJS',
        ]);
    }

    public function test_session_is_created_and_started_on_waha(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        Http::fake([
            self::WAHA_URL . '/api/sessions' => Http::response([
                'name' => 'school-' . $school->id . '-atendimento',
                'status' => WahaService::STATUS_STARTING,
                'engine' => ['engine' => 'WEBJS'],
            ]),
        ]);

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/whatsapp/sessions', ['label' => 'Atendimento'])
            ->assertCreated()
            ->assertJsonPath('status', WahaService::STATUS_STARTING)
            ->assertJsonPath('school_id', $school->id);

        $this->assertSame(
            'school-' . $school->id . '-atendimento',
            $response->json('session_name')
        );

        Http::assertSent(function (ClientRequest $request) use ($school) {
            return $request->url() === self::WAHA_URL . '/api/sessions'
                && $request->method() === 'POST'
                && $request->header('X-Api-Key') === ['chave-de-teste']
                && $request['name'] === 'school-' . $school->id . '-atendimento'
                && $request['start'] === true
                && $request['config']['webhooks'][0]['url'] === 'https://api.exemplo.com/api/v1/webhooks/waha'
                && $request['config']['webhooks'][0]['events'] === ['session.status', 'message'];
        });
    }

    public function test_qr_code_is_returned_for_pairing(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school, WahaService::STATUS_STARTING);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'name' => $session->session_name,
                'status' => WahaService::STATUS_SCAN_QR_CODE,
                'engine' => ['engine' => 'WEBJS'],
            ]),
            self::WAHA_URL . '/api/' . $session->session_name . '/auth/qr' => Http::response([
                'mimetype' => 'image/png',
                'data' => 'base64-do-qr',
            ]),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/whatsapp/sessions/{$session->id}/qr")
            ->assertOk()
            ->assertJsonPath('status', WahaService::STATUS_SCAN_QR_CODE)
            ->assertJsonPath('data', 'base64-do-qr');

        $this->assertSame(WahaService::STATUS_SCAN_QR_CODE, $session->fresh()->status);
    }

    public function test_qr_code_is_not_requested_when_session_is_already_connected(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_WORKING,
                'me' => ['id' => '5511999999999@c.us', 'pushName' => 'Escola'],
            ]),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/whatsapp/sessions/{$session->id}/qr")
            ->assertOk()
            ->assertJsonPath('status', WahaService::STATUS_WORKING)
            ->assertJsonPath('me.id', '5511999999999@c.us');

        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/auth/qr'));
    }

    public function test_text_message_is_sent_to_the_resolved_chat_id(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_WORKING,
                'me' => ['id' => '5511999999999@c.us', 'pushName' => 'Escola'],
            ]),
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response([
                'numberExists' => true,
                'chatId' => '551188887777@c.us',
                'pn' => '551188887777@c.us',
            ]),
            self::WAHA_URL . '/api/sendText' => Http::response(['id' => 'true_551188887777@c.us_ABC']),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/send-text", [
            'phone' => '+55 11 8888-7777',
            'text' => 'Reuniao de pais na sexta.',
        ])->assertOk()->assertJsonPath('id', 'true_551188887777@c.us_ABC');

        Http::assertSent(function (ClientRequest $request) use ($session) {
            return $request->url() === self::WAHA_URL . '/api/sendText'
                && $request['session'] === $session->session_name
                && $request['chatId'] === '551188887777@c.us'
                && $request['text'] === 'Reuniao de pais na sexta.';
        });
    }

    public function test_text_message_is_refused_when_session_is_not_working(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school, WahaService::STATUS_WORKING);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_SCAN_QR_CODE,
            ]),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/send-text", [
            'phone' => '5511988887777',
            'text' => 'Oi',
        ])->assertStatus(409)->assertJsonPath('code', 'SESSION_NOT_WORKING');

        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/api/sendText'));
    }

    public function test_text_message_is_refused_for_number_without_whatsapp(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_WORKING,
            ]),
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response(['numberExists' => false]),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/send-text", [
            'phone' => '5511900000000',
            'text' => 'Oi',
        ])->assertStatus(422)->assertJsonPath('code', 'NUMBER_NOT_ON_WHATSAPP');
    }

    public function test_image_is_sent_with_caption(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_WORKING,
            ]),
            self::WAHA_URL . '/api/sendImage' => Http::response(['id' => 'msg-imagem']),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/send-image", [
            'chat_id' => '551188887777@c.us',
            'url' => 'https://exemplo.com/boletim.jpg',
            'caption' => 'Boletim do mes',
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::WAHA_URL . '/api/sendImage'
                && $request['chatId'] === '551188887777@c.us'
                && $request['file']['url'] === 'https://exemplo.com/boletim.jpg'
                && $request['file']['mimetype'] === 'image/jpeg'
                && $request['caption'] === 'Boletim do mes';
        });

        // chat_id informado dispensa a consulta de existencia do numero
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'check-exists'));
    }

    public function test_logout_disconnects_the_device(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);
        $session->update(['me_id' => '5511999999999@c.us', 'me_push_name' => 'Escola']);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name . '/logout' => Http::response([]),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/logout")->assertOk();

        $fresh = $session->fresh();
        $this->assertSame(WahaService::STATUS_STOPPED, $fresh->status);
        $this->assertNull($fresh->me_id);
        $this->assertNull($fresh->me_push_name);
    }

    public function test_stop_keeps_the_session_registered(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name . '/stop' => Http::response([]),
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([
                'status' => WahaService::STATUS_STOPPED,
            ]),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/stop")
            ->assertOk()
            ->assertJsonPath('status', WahaService::STATUS_STOPPED);

        $this->assertDatabaseHas('whatsapp_instances', ['id' => $session->id]);
    }

    public function test_session_is_deleted_on_waha_and_locally(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response([]),
        ]);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/whatsapp/sessions/{$session->id}")->assertNoContent();

        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'DELETE'
            && $request->url() === self::WAHA_URL . '/api/sessions/' . $session->session_name);

        $this->assertDatabaseMissing('whatsapp_instances', ['id' => $session->id]);
    }

    public function test_session_missing_on_waha_is_still_removed_locally(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response(['message' => 'not found'], 404),
        ]);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/whatsapp/sessions/{$session->id}")->assertNoContent();
        $this->assertDatabaseMissing('whatsapp_instances', ['id' => $session->id]);
    }

    public function test_waha_failure_becomes_bad_gateway(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->sessionFor($school);

        Http::fake([
            self::WAHA_URL . '/api/sessions/' . $session->session_name => Http::response(['message' => 'boom'], 500),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/whatsapp/sessions/{$session->id}")
            ->assertStatus(502)
            ->assertJsonPath('code', 'WAHA_ERROR');
    }

    public function test_requests_fail_cleanly_when_waha_is_not_configured(): void
    {
        config(['services.waha.url' => null, 'services.waha.key' => null]);
        Http::fake();

        ['admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/whatsapp/sessions', ['label' => 'Principal'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'WAHA_ERROR');

        Http::assertNothingSent();
    }

    public function test_session_of_another_school_is_not_reachable(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');
        $session = $this->sessionFor($other);

        Http::fake();

        Sanctum::actingAs($admin);

        $status = $this->getJson("/api/v1/whatsapp/sessions/{$session->id}")->status();
        $this->assertContains($status, [403, 404]);

        $this->postJson("/api/v1/whatsapp/sessions/{$session->id}/send-text", [
            'phone' => '5511988887777',
            'text' => 'Oi',
        ]);

        Http::assertNothingSent();
    }

    public function test_index_only_lists_sessions_of_the_authenticated_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');
        $mine = $this->sessionFor($school);
        $this->sessionFor($other);

        Http::fake([
            self::WAHA_URL . '/api/sessions/*' => Http::response(['status' => WahaService::STATUS_WORKING]),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/whatsapp/sessions')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $mine->id);
    }
}
