<?php

namespace Tests\Feature;

use App\Models\WhatsAppInstance;
use App\Services\WahaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    private const HMAC_KEY = 'segredo-do-webhook';

    private function sessionRecord(): WhatsAppInstance
    {
        ['school' => $school] = $this->createSchool();

        return WhatsAppInstance::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'session_name' => 'school-' . $school->id . '-principal',
            'status' => WahaService::STATUS_STARTING,
        ]);
    }

    private function postWebhook(array $payload, ?string $hmacKey = null): TestResponse
    {
        $body = json_encode($payload);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        if ($hmacKey !== null) {
            $headers['HTTP_X_WEBHOOK_HMAC'] = hash_hmac('sha512', $body, $hmacKey);
            $headers['HTTP_X_WEBHOOK_HMAC_ALGORITHM'] = 'sha512';
        }

        return $this->call('POST', '/api/v1/webhooks/waha', [], [], [], $headers, $body);
    }

    public function test_session_status_event_updates_the_local_session(): void
    {
        config(['services.waha.webhook_hmac_key' => null]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'session.status',
            'session' => $session->session_name,
            'me' => ['id' => '5511999999999@c.us', 'pushName' => 'Escola Teste'],
            'engine' => 'WEBJS',
            'payload' => ['status' => WahaService::STATUS_WORKING],
        ])->assertOk()->assertJsonPath('success', true);

        $fresh = $session->fresh();
        $this->assertSame(WahaService::STATUS_WORKING, $fresh->status);
        $this->assertSame('5511999999999@c.us', $fresh->me_id);
        $this->assertSame('Escola Teste', $fresh->me_push_name);
        $this->assertNotNull($fresh->last_status_at);
    }

    public function test_scan_qr_code_status_is_recorded(): void
    {
        config(['services.waha.webhook_hmac_key' => null]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'session.status',
            'session' => $session->session_name,
            'payload' => ['status' => WahaService::STATUS_SCAN_QR_CODE],
        ])->assertOk();

        $this->assertTrue($session->fresh()->isWaitingQrCode());
    }

    public function test_unknown_session_is_ignored(): void
    {
        config(['services.waha.webhook_hmac_key' => null]);

        $this->postWebhook([
            'event' => 'session.status',
            'session' => 'sessao-que-nao-existe',
            'payload' => ['status' => WahaService::STATUS_WORKING],
        ])->assertOk()->assertJsonPath('ignored', 'sessao desconhecida');
    }

    public function test_other_events_do_not_change_the_status(): void
    {
        config(['services.waha.webhook_hmac_key' => null]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'message',
            'session' => $session->session_name,
            'payload' => ['from' => '5511988887777@c.us', 'body' => 'Oi'],
        ])->assertOk();

        $this->assertSame(WahaService::STATUS_STARTING, $session->fresh()->status);
    }

    public function test_valid_hmac_signature_is_accepted(): void
    {
        config(['services.waha.webhook_hmac_key' => self::HMAC_KEY]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'session.status',
            'session' => $session->session_name,
            'payload' => ['status' => WahaService::STATUS_WORKING],
        ], self::HMAC_KEY)->assertOk();

        $this->assertSame(WahaService::STATUS_WORKING, $session->fresh()->status);
    }

    public function test_invalid_hmac_signature_is_rejected(): void
    {
        config(['services.waha.webhook_hmac_key' => self::HMAC_KEY]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'session.status',
            'session' => $session->session_name,
            'payload' => ['status' => WahaService::STATUS_WORKING],
        ], 'chave-errada')->assertStatus(401);

        $this->assertSame(WahaService::STATUS_STARTING, $session->fresh()->status);
    }

    public function test_missing_hmac_signature_is_rejected_when_key_is_configured(): void
    {
        config(['services.waha.webhook_hmac_key' => self::HMAC_KEY]);
        $session = $this->sessionRecord();

        $this->postWebhook([
            'event' => 'session.status',
            'session' => $session->session_name,
            'payload' => ['status' => WahaService::STATUS_WORKING],
        ])->assertStatus(401);

        $this->assertSame(WahaService::STATUS_STARTING, $session->fresh()->status);
    }
}
