<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    public function test_banner_can_be_created_without_link(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/banners', [
            'name' => 'Matrículas abertas',
            'description' => 'Campanha de matrículas',
            'image_url' => 'https://example.com/banner.png',
            'status' => 'active',
            'position' => 'home',
        ])->assertCreated()
            ->assertJsonPath('link', null);

        $this->assertDatabaseHas('banners', [
            'school_id' => $school->id,
            'name' => 'Matrículas abertas',
            'link' => null,
        ]);
    }

    public function test_banner_is_assigned_to_the_authenticated_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/banners', [
            'name' => 'Com link',
            'description' => 'desc',
            'image_url' => 'https://example.com/banner.png',
            'status' => 'active',
            'position' => 'home',
            'link' => 'https://example.com/promo',
        ])->assertCreated()
            ->assertJsonPath('school_id', $school->id);
    }
}
