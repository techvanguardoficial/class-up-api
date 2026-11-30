<?php

namespace Tests\Feature;

use App\Jobs\SendOverduePaymentReminder;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PaymentReminder;
use App\Models\School;
use App\Models\Student;
use App\Models\WhatsAppInstance;
use App\Services\WahaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class OverduePaymentReminderTest extends TestCase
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
            'billing.reminders.enabled' => true,
            'billing.reminders.mark_late' => true,
            'billing.reminders.days_overdue' => '1,5,15',
            'billing.reminders.resend_after_days' => 3,
            'billing.reminders.message' => 'Ola :guardian, a mensalidade de :student de R$ :amount venceu em :due_date (:days dia(s)).',
        ]);
    }

    private function connectedSession(School $school): WhatsAppInstance
    {
        return WhatsAppInstance::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'session_name' => 'school-' . $school->id . '-principal',
            'status' => WahaService::STATUS_WORKING,
        ]);
    }

    private function studentWithGuardian(School $school, ?string $phone = '5511988887777'): Student
    {
        $student = $this->createStudent($school);

        $guardian = Guardian::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'user_id' => \App\Models\User::factory()->create(['school_id' => $school->id])->id,
            'name' => 'Maria Responsavel',
            'phone' => $phone,
        ]);

        $guardian->students()->attach($student->id, ['relationship' => 'mae']);

        return $student->fresh();
    }

    private function fakeWahaOk(): void
    {
        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response([
                'numberExists' => true,
                'chatId' => '5511988887777@c.us',
            ]),
            self::WAHA_URL . '/api/sendText' => Http::response(['id' => 'msg-123']),
        ]);
    }

    public function test_pending_payment_past_due_is_marked_late_and_notified(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'pending',
            'due_date' => now()->subDay()->startOfDay(),
            'amount' => 250,
        ]);

        $this->fakeWahaOk();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $this->assertSame('late', $payment->fresh()->status);

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SENT, $reminder->status);
        $this->assertSame('5511988887777@c.us', $reminder->chat_id);
        $this->assertSame(1, $reminder->days_overdue);
        $this->assertNotNull($reminder->sent_at);

        Http::assertSent(function (ClientRequest $request) use ($school) {
            return $request->url() === self::WAHA_URL . '/api/sendText'
                && $request['session'] === 'school-' . $school->id . '-principal'
                && str_contains($request['text'], 'Maria Responsavel')
                && str_contains($request['text'], '250,00')
                && str_contains($request['text'], '1 dia(s)');
        });
    }

    public function test_payment_is_not_notified_twice_inside_the_resend_window(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        $this->fakeWahaOk();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();
        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $this->assertSame(
            1,
            PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->count()
        );
    }

    public function test_only_configured_overdue_days_are_notified(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        // 1 dia de atraso: entra. 3 dias: fora da lista 1,5,15.
        $devido = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);
        $foraDaJanela = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDays(3)->startOfDay(),
        ]);

        $this->fakeWahaOk();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $this->assertDatabaseHas('payment_reminders', ['payment_id' => $devido->id]);
        $this->assertDatabaseMissing('payment_reminders', ['payment_id' => $foraDaJanela->id]);
    }

    public function test_all_days_option_notifies_every_overdue_payment(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDays(3)->startOfDay(),
        ]);

        $this->fakeWahaOk();

        $this->artisan('payments:remind-overdue --sync --all-days')->assertSuccessful();

        $this->assertDatabaseHas('payment_reminders', [
            'payment_id' => $payment->id,
            'status' => PaymentReminder::STATUS_SENT,
        ]);
    }

    public function test_paid_payment_is_never_notified(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $this->createPayment($student, [
            'status' => 'paid',
            'due_date' => now()->subDays(5)->startOfDay(),
            'paid_date' => now()->subDays(4),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $this->assertDatabaseCount('payment_reminders', 0);
        Http::assertNothingSent();
    }

    public function test_school_without_connected_session_is_skipped_with_reason(): void
    {
        ['school' => $school] = $this->createSchool();
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SKIPPED, $reminder->status);
        $this->assertStringContainsString('sem sessao', $reminder->error);
        Http::assertNothingSent();
    }

    public function test_guardian_without_phone_and_school_without_phone_is_skipped(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->assertNull($school->phone, 'Cenario exige escola sem telefone (sem fallback possivel).');
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school, null);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SKIPPED, $reminder->status);
        $this->assertStringContainsString('telefone', $reminder->error);
    }

    public function test_school_phone_receives_the_notice_when_no_guardian_has_phone(): void
    {
        ['school' => $school] = $this->createSchool();
        $school->update(['phone' => '5511977776666']);
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school, null);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
            'amount' => 250,
        ]);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response([
                'numberExists' => true,
                'chatId' => '5511977776666@c.us',
            ]),
            self::WAHA_URL . '/api/sendText' => Http::response(['id' => 'msg-escola']),
        ]);

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SENT, $reminder->status);
        $this->assertSame(PaymentReminder::RECIPIENT_SCHOOL, $reminder->recipient);
        $this->assertSame('5511977776666', $reminder->phone);
        $this->assertNull($reminder->guardian_id);
        // O motivo do fallback fica registrado junto do envio.
        $this->assertStringContainsString('telefone', $reminder->error);

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::WAHA_URL . '/api/sendText'
                && $request['chatId'] === '5511977776666@c.us'
                && str_contains($request['text'], 'Aviso interno')
                && str_contains($request['text'], '250,00')
                && ! str_contains($request['text'], 'Ola Maria');
        });
    }

    public function test_fallback_can_be_disabled(): void
    {
        config(['billing.reminders.fallback_to_school' => false]);

        ['school' => $school] = $this->createSchool();
        $school->update(['phone' => '5511977776666']);
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school, null);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SKIPPED, $reminder->status);
        $this->assertSame(PaymentReminder::RECIPIENT_GUARDIAN, $reminder->recipient);
        Http::assertNothingSent();
    }

    public function test_fallback_is_not_used_when_the_guardian_has_phone(): void
    {
        ['school' => $school] = $this->createSchool();
        $school->update(['phone' => '5511977776666']);
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        $this->fakeWahaOk();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::RECIPIENT_GUARDIAN, $reminder->recipient);
        $this->assertSame('5511988887777', $reminder->phone);

        Http::assertSent(fn (ClientRequest $request) => $request->url() !== self::WAHA_URL . '/api/sendText'
            || str_contains($request['text'], 'Ola Maria Responsavel'));
    }

    public function test_school_phone_without_whatsapp_is_recorded_as_skipped(): void
    {
        ['school' => $school] = $this->createSchool();
        $school->update(['phone' => '5511900000000']);
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school, null);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response(['numberExists' => false]),
        ]);

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_SKIPPED, $reminder->status);
        $this->assertSame(PaymentReminder::RECIPIENT_SCHOOL, $reminder->recipient);
        $this->assertStringContainsString('sem WhatsApp', $reminder->error);
    }

    public function test_waha_failure_is_recorded_as_failed(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response([
                'numberExists' => true,
                'chatId' => '5511988887777@c.us',
            ]),
            self::WAHA_URL . '/api/sendText' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $reminder = PaymentReminder::withoutGlobalScopes()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(PaymentReminder::STATUS_FAILED, $reminder->status);
        $this->assertStringContainsString('500', $reminder->error);
    }

    public function test_dry_run_sends_nothing(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --dry-run')->assertSuccessful();

        $this->assertDatabaseCount('payment_reminders', 0);
        Http::assertNothingSent();
    }

    public function test_command_queues_one_job_per_payment_by_default(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Queue::fake();
        Http::fake();

        $this->artisan('payments:remind-overdue')->assertSuccessful();

        Queue::assertPushed(
            SendOverduePaymentReminder::class,
            fn (SendOverduePaymentReminder $job) => $job->paymentId === $payment->id
        );
    }

    public function test_job_skips_payment_paid_after_being_queued(): void
    {
        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $payment->update(['status' => 'paid', 'paid_date' => now()]);

        (new SendOverduePaymentReminder($payment->id))->handle(app(\App\Services\PaymentReminderService::class));

        $this->assertDatabaseCount('payment_reminders', 0);
        Http::assertNothingSent();
    }

    public function test_disabled_feature_does_nothing(): void
    {
        config(['billing.reminders.enabled' => false]);

        ['school' => $school] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);
        $payment = $this->createPayment($student, [
            'status' => 'pending',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        $this->artisan('payments:remind-overdue --sync')->assertSuccessful();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseCount('payment_reminders', 0);
    }

    public function test_school_can_send_the_reminder_manually(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDays(2)->startOfDay(),
        ]);

        $this->fakeWahaOk();

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/payments/{$payment->id}/send-reminder")
            ->assertOk()
            ->assertJsonPath('sent', 1);

        $this->getJson("/api/v1/payments/{$payment->id}/reminders")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.status', PaymentReminder::STATUS_SENT);
    }

    public function test_manual_reminder_is_refused_for_paid_payment(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $this->connectedSession($school);
        $student = $this->studentWithGuardian($school);

        $payment = $this->createPayment($student, [
            'status' => 'paid',
            'due_date' => now()->subDays(2)->startOfDay(),
            'paid_date' => now()->subDay(),
        ]);

        Http::fake();

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/payments/{$payment->id}/send-reminder")
            ->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_ALREADY_PAID');

        Http::assertNothingSent();
    }

    public function test_manual_reminder_of_another_school_is_forbidden(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');
        $this->connectedSession($other);
        $student = $this->studentWithGuardian($other);

        $payment = $this->createPayment($student, [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        Http::fake();

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/payments/{$payment->id}/send-reminder")->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_reminders_only_cover_payments_of_the_school_filter(): void
    {
        ['school' => $schoolA] = $this->createSchool('Escola A');
        ['school' => $schoolB] = $this->createSchool('Escola B');
        $this->connectedSession($schoolA);
        $this->connectedSession($schoolB);

        $paymentA = $this->createPayment($this->studentWithGuardian($schoolA), [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);
        $paymentB = $this->createPayment($this->studentWithGuardian($schoolB), [
            'status' => 'late',
            'due_date' => now()->subDay()->startOfDay(),
        ]);

        $this->fakeWahaOk();

        $this->artisan("payments:remind-overdue --sync --school={$schoolA->id}")->assertSuccessful();

        $this->assertDatabaseHas('payment_reminders', ['payment_id' => $paymentA->id]);
        $this->assertDatabaseMissing('payment_reminders', ['payment_id' => $paymentB->id]);
    }
}
