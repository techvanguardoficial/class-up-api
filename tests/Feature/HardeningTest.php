<?php

namespace Tests\Feature;

use App\Broadcasting\SchoolChannel;
use App\Events\AttendanceRecorded;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Feature;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    // ------------------------------------------------- exclusao logica (4)

    public function test_deleting_a_student_is_reversible_and_keeps_history(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school);
        $payment = $this->createPayment($student, ['status' => 'late', 'due_date' => now()->subDay()]);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/students/{$student->id}")->assertNoContent();

        // Registro preservado com deleted_at, e o pagamento continua la.
        $this->assertSoftDeleted('students', ['id' => $student->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);

        // Fora das listagens e do show.
        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/students/{$student->id}")->assertNotFound();
    }

    // ---------------------------------------------------- paginacao (6)

    public function test_attendance_listing_is_paginated_and_respects_per_page(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->createClassSession($school);
        $student = $this->createStudent($school);

        foreach (range(1, 7) as $day) {
            Attendance::withoutGlobalScopes()->create([
                'school_id' => $school->id,
                'class_session_id' => $session->id,
                'student_id' => $student->id,
                'date' => now()->subDays($day)->toDateString(),
                'status' => 'present',
            ]);
        }

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/attendances')
            ->assertOk()
            ->assertJsonPath('total', 7)
            ->assertJsonCount(7, 'data');

        $this->getJson('/api/v1/attendances?per_page=3')
            ->assertOk()
            ->assertJsonPath('per_page', 3)
            ->assertJsonCount(3, 'data');
    }

    public function test_per_page_is_capped(): void
    {
        ['admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/attendances?per_page=5000')
            ->assertOk()
            ->assertJsonPath('per_page', 100);
    }

    // -------------------------------------------- ficha do aluno (7)

    public function test_student_show_no_longer_embeds_unbounded_history(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school);
        $this->createPayment($student);

        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/v1/students/{$student->id}")->assertOk();

        $this->assertArrayHasKey('guardians', $response->json());
        $this->assertArrayNotHasKey('payments', $response->json());
        $this->assertArrayNotHasKey('attendances', $response->json());
        $this->assertArrayNotHasKey('enrollments', $response->json());
    }

    public function test_student_sub_resources_are_paginated_and_scoped(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other, 'admin' => $otherAdmin] = $this->createSchool('Escola B');
        $student = $this->createStudent($school);
        $this->createPayment($student);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/students/{$student->id}/payments")
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->getJson("/api/v1/students/{$student->id}/attendances")
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->getJson("/api/v1/students/{$student->id}/grades")->assertOk();
        $this->getJson("/api/v1/students/{$student->id}/enrollments")->assertOk();

        // Admin de outra escola nao alcanca
        Sanctum::actingAs($otherAdmin);
        $status = $this->getJson("/api/v1/students/{$student->id}/payments")->status();
        $this->assertContains($status, [403, 404]);
    }

    // ------------------------------------------------- features (8)

    private function attachFeature(Subscription $subscription, string $name, ?int $limit = null): Feature
    {
        $feature = Feature::firstOrCreate(['name' => $name], ['description' => $name]);
        $subscription->plan->features()->syncWithoutDetaching([$feature->id => ['limit' => $limit]]);

        return $feature;
    }

    public function test_plan_without_features_keeps_access_open(): void
    {
        ['admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        // Plano de teste nao declara nenhuma feature: falha-aberta.
        $this->getJson('/api/v1/grades')->assertOk();
    }

    public function test_feature_not_included_in_the_plan_is_blocked(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $subscription = $admin->subscription;
        $this->attachFeature($subscription, 'gerenciar_turmas');

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/grades')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_UNAVAILABLE');

        // A feature declarada continua liberada.
        $this->getJson('/api/v1/classrooms')->assertOk();
    }

    public function test_feature_limit_is_enforced_per_month(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $subscription = $admin->subscription;
        $feature = $this->attachFeature($subscription, 'gerar_certificados', 1);

        FeatureUsage::create([
            'subscription_id' => $subscription->id,
            'feature_id' => $feature->id,
            'month' => now()->format('Y-m'),
            'count' => 1,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/certificates')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_LIMIT_EXCEEDED');
    }

    public function test_issuing_a_certificate_counts_against_the_plan(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $subscription = $admin->subscription;
        $feature = $this->attachFeature($subscription, 'gerar_certificados', 5);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/certificates', [
            'student_id' => $this->createStudent($school)->id,
            'template_id' => $this->createCertificateTemplate($school)->id,
            'course_name' => 'Curso de Teste',
            'instructor_name' => 'Professor',
            'issue_date' => now()->toDateString(),
        ])->assertCreated();

        $this->assertDatabaseHas('feature_usage', [
            'subscription_id' => $subscription->id,
            'feature_id' => $feature->id,
            'month' => now()->format('Y-m'),
            'count' => 1,
        ]);
    }

    // ------------------------------------------------- broadcast (9)

    public function test_attendance_broadcasts_on_the_school_private_channel(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->createClassSession($school);
        $student = $this->createStudent($school);

        // Lancar frequencia passou a exigir matricula ativa na turma da
        // aula; este teste cuida do broadcast, nao daquela regra.
        Enrollment::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'classroom_id' => $session->classroom_id,
            'status' => 'active',
            'year' => (int) now()->format('Y'),
        ]);

        Event::fake([AttendanceRecorded::class]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/attendances', [
            'class_session_id' => $session->id,
            'student_id' => $student->id,
            'date' => now()->toDateString(),
            'status' => 'present',
        ])->assertCreated();

        Event::assertDispatched(AttendanceRecorded::class, function (AttendanceRecorded $event) use ($school, $student) {
            $channels = $event->broadcastOn();

            return $channels[0] instanceof PrivateChannel
                && $channels[0]->name === 'private-school.' . $school->id
                && $event->broadcastWith()['student_id'] === $student->id
                && $event->broadcastAs() === 'attendance.recorded';
        });
    }

    public function test_school_channel_only_admits_users_of_that_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['admin' => $outsider] = $this->createSchool('Escola B');
        $channel = new SchoolChannel();

        $this->assertTrue($channel->join($admin, $school->id));
        $this->assertFalse($channel->join($outsider, $school->id));

        $withoutSchool = User::factory()->create(['school_id' => null]);
        $this->assertFalse($channel->join($withoutSchool, $school->id));
    }

    // ------------------------------------------------- webhook (10)

    public function test_checkout_session_completed_creates_the_subscription(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_teste']);

        ['school' => $school] = $this->createSchool();
        Subscription::withoutGlobalScopes()->where('school_id', $school->id)->delete();
        $admin = User::where('school_id', $school->id)->firstOrFail();
        $plan = Plan::firstOrFail();

        $event = [
            'id' => 'evt_checkout_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_teste',
                'object' => 'checkout.session',
                'customer' => 'cus_teste',
                'subscription' => 'sub_teste',
                'metadata' => ['user_id' => $admin->id, 'plan_id' => $plan->id],
            ]],
        ];

        $payload = json_encode($event);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_teste');

        $this->call(
            'POST',
            '/api/v1/webhooks/stripe',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            ],
            $payload
        )->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $admin->id,
            'school_id' => $school->id,
            'stripe_subscription_id' => 'sub_teste',
            'stripe_customer_id' => 'cus_teste',
            'status' => 'active',
        ]);
    }
}
