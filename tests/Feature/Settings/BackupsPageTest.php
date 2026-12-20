<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Backups;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class BackupsPageTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/backups-page-'.uniqid();
        mkdir($this->dir, 0755, true);
        config(['backup.path' => $this->dir]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->dir));
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function backup(string $name, string $content = 'x', ?int $mtime = null): void
    {
        file_put_contents("{$this->dir}/{$name}", $content);
        $mtime === null || touch("{$this->dir}/{$name}", $mtime);
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(route('settings.backups'))->assertRedirect(route('login'));
    }

    public function test_a_non_admin_gets_403(): void
    {
        $this->actingAs(User::factory()->create())->get(route('settings.backups'))->assertForbidden();
    }

    public function test_a_non_admin_cannot_mount_the_component(): void
    {
        Livewire::actingAs(User::factory()->create())->test(Backups::class)->assertForbidden();
    }

    public function test_an_admin_sees_the_page(): void
    {
        $this->actingAs($this->admin())->get(route('settings.backups'))->assertOk();
    }

    public function test_the_list_is_newest_first_with_the_latest_on_top(): void
    {
        $this->backup('backup-2026-01-01-100000.sqlite', str_repeat('a', 2048), now()->subDays(2)->timestamp);
        $this->backup('backup-2026-01-02-100000.sqlite', 'b', now()->subHour()->timestamp);
        $this->actingAs($this->admin());

        Livewire::test(Backups::class)
            ->assertSeeHtml('data-latest')
            ->assertSee('1 hour ago')
            ->assertSeeInOrder(['backup-2026-01-02-100000.sqlite', 'backup-2026-01-01-100000.sqlite'])
            ->assertSee('2.0 KB')->assertSee('UTC')
            ->assertSeeHtml(route('settings.backups.download', 'backup-2026-01-02-100000.sqlite'));
    }

    public function test_without_backups_the_empty_state_shows(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(Backups::class)
            ->assertSee(__('backup.none'))
            ->assertDontSeeHtml('data-latest');
    }

    public function test_the_nav_link_is_for_admins_only(): void
    {
        $link = 'href="'.route('settings.backups').'"';

        $this->actingAs($this->admin())->get(route('settings.profile'))->assertSee($link, false);
        $this->actingAs(User::factory()->create())->get(route('settings.profile'))->assertDontSee($link, false);
    }

    public function test_an_admin_downloads_a_backup_as_attachment(): void
    {
        $this->backup('backup-2026-01-01-100000.sqlite', 'DATA');

        $response = $this->actingAs($this->admin())->get(route('settings.backups.download', 'backup-2026-01-01-100000.sqlite'));

        $response->assertOk()->assertDownload('backup-2026-01-01-100000.sqlite');
        $this->assertSame('DATA', file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_a_non_admin_cannot_download(): void
    {
        $this->backup('backup-2026-01-01-100000.sqlite');

        $this->actingAs(User::factory()->create())->get(route('settings.backups.download', 'backup-2026-01-01-100000.sqlite'))->assertForbidden();
    }

    public function test_a_guest_cannot_download(): void
    {
        $this->backup('backup-2026-01-01-100000.sqlite');

        $this->get(route('settings.backups.download', 'backup-2026-01-01-100000.sqlite'))->assertRedirect(route('login'));
    }

    public function test_anything_but_a_backup_file_is_404(): void
    {
        $this->backup('other.txt');
        $this->backup('study-2026-01-01-100000.sqlite');
        $this->backup('backup-2026-01-01-100000.sqlite.part');
        $this->actingAs($this->admin());

        foreach (['other.txt', 'study-2026-01-01-100000.sqlite', 'backup-2026-01-01-100000.sqlite.part', 'backup-2026-05-05-100000.sqlite', '..', '..%2F.env', 'backup-..-.sqlite'] as $name) {
            $this->get('/settings/backups/'.$name)->assertNotFound();
        }
    }
}
