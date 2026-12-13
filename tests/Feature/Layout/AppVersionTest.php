<?php

namespace Tests\Feature\Layout;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionTest extends TestCase
{
    use RefreshDatabase;

    private string $versionFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->versionFile = storage_path('app/version.txt');
        @unlink($this->versionFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->versionFile);
        parent::tearDown();
    }

    public function test_the_build_version_shows_on_app_and_auth_pages(): void
    {
        file_put_contents($this->versionFile, "Studie-JanNiclas-Loosen v1.2.0\n");

        $this->get(route('login'))->assertSee('Studie-JanNiclas-Loosen v1.2.0');

        $this->actingAs(User::factory()->create())
            ->get(route('experts'))
            ->assertSee('data-app-version', false)
            ->assertSee('Studie-JanNiclas-Loosen v1.2.0');
    }
}
