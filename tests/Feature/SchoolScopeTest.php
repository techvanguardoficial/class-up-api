<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\StudentPaymentPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

/**
 * Isolamento por escola nos recursos que dependem de checagem explícita:
 * banners (school_id próprio) e pagamentos / planos do aluno (isolados via aluno).
 */
class SchoolScopeTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    public function test_admin_cannot_read_banner_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');

        $banner = Banner::withoutGlobalScopes()->create([
            'school_id' => $otherSchool->id,
            'name' => 'Banner alheio',
            'description' => 'desc',
            'image_url' => 'https://example.com/b.png',
            'status' => 'active',
            'position' => 'home',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/v1/banners/{$banner->id}");

        $this->assertContains($response->status(), [403, 404]);
        $response->assertJsonMissing(['name' => 'Banner alheio']);
    }

    public function test_admin_cannot_update_banner_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');

        $banner = Banner::withoutGlobalScopes()->create([
            'school_id' => $otherSchool->id,
            'name' => 'Banner alheio',
            'description' => 'desc',
            'image_url' => 'https://example.com/b.png',
            'status' => 'active',
            'position' => 'home',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->putJson("/api/v1/banners/{$banner->id}", ['name' => 'Invadido']);

        $this->assertContains($response->status(), [403, 404]);
        $this->assertSame('Banner alheio', $banner->fresh()->name);
    }

    public function test_banner_index_only_returns_own_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');

        foreach ([[$school, 'Meu banner'], [$otherSchool, 'Banner alheio']] as [$owner, $name]) {
            Banner::withoutGlobalScopes()->create([
                'school_id' => $owner->id,
                'name' => $name,
                'description' => 'desc',
                'image_url' => 'https://example.com/b.png',
                'status' => 'active',
                'position' => 'home',
            ]);
        }

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/banners')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Meu banner');
    }

    public function test_admin_cannot_read_payment_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');
        $payment = $this->createPayment($this->createStudent($otherSchool));

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/payments/{$payment->id}")
            ->assertForbidden();
    }

    public function test_admin_cannot_mark_payment_of_another_school_as_paid(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');
        $payment = $this->createPayment($this->createStudent($otherSchool));

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/payments/{$payment->id}/mark-as-paid")
            ->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_admin_cannot_delete_payment_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');
        $payment = $this->createPayment($this->createStudent($otherSchool));

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/payments/{$payment->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
    }

    public function test_admin_can_mark_own_payment_as_paid(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $payment = $this->createPayment($this->createStudent($school));

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/payments/{$payment->id}/mark-as-paid")
            ->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_admin_cannot_update_student_payment_plan_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');

        $plan = StudentPaymentPlan::create([
            'student_id' => $this->createStudent($otherSchool)->id,
            'school_payment_plan_id' => $this->createSchoolPaymentPlan($otherSchool)->id,
            'start_date' => now()->toDateString(),
            'active' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/student-payment-plans/{$plan->id}", ['due_day' => 28])
            ->assertForbidden();

        $this->assertNotSame(28, $plan->fresh()->due_day);
    }

    public function test_admin_cannot_delete_student_payment_plan_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');

        $plan = StudentPaymentPlan::create([
            'student_id' => $this->createStudent($otherSchool)->id,
            'school_payment_plan_id' => $this->createSchoolPaymentPlan($otherSchool)->id,
            'start_date' => now()->toDateString(),
            'active' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/student-payment-plans/{$plan->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('student_payment_plans', ['id' => $plan->id]);
    }
}
