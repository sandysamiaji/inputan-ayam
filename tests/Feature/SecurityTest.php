<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WeeklyStandard;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use DatabaseTransactions;

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . '/nochi-sec-' . uniqid();
        config(['logging.channels.security.path' => $this->logDir . '/security.log']);
    }

    private function securityLog(): string
    {
        return implode('', array_map('file_get_contents', glob($this->logDir . '/*.log')));
    }

    private function makeUser(array $attributes = []): User
    {
        $name = 'sec_' . uniqid();

        return User::create($attributes + [
            'name' => $name, 'username' => $name, 'email' => $name . '@example.test',
            'password' => 'rahasia-123', 'role' => 'user', 'is_active' => true,
        ]);
    }

    public function test_public_maintenance_routes_are_gone(): void
    {
        $before = WeeklyStandard::max('id');
        $this->get('/clear-cache')->assertNotFound();
        $this->get('/seed-standards')->assertNotFound();
        $this->assertSame($before, WeeklyStandard::max('id'));
        $this->assertStringContainsString('seed-standards', $this->securityLog());
    }

    public function test_unknown_permission_is_denied_and_route_keys_are_registered(): void
    {
        $this->assertFalse(PermissionService::canAccess($this->makeUser(), 'izin_tidak_ada'));

        $registered = [];
        foreach (PermissionService::getAllPermissions() as $category) {
            $registered = array_merge($registered, array_keys($category['items']));
        }
        foreach (app('router')->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $this->assertContains(substr($middleware, 11), $registered, $route->uri());
                }
            }
        }
    }

    public function test_warehouse_and_quarantine_follow_permissions(): void
    {
        $user = $this->makeUser();
        foreach (['warehouse_btn_add', 'warehouse_btn_manage', 'dash_card_mortality_click'] as $key) {
            $user->permissionsList()->create(['permission_key' => $key, 'is_enabled' => false]);
        }
        $this->actingAs($user);
        $this->post('/gudang/store', [])->assertRedirect('/')->assertSessionHas('error');
        $this->delete('/gudang/1/destroy')->assertRedirect('/')->assertSessionHas('error');
        $this->get('/gudang/mortalitas')->assertRedirect('/');
        $this->assertStringContainsString('gudang/1/destroy', $this->securityLog());
    }

    public function test_audit_never_contains_password_hash(): void
    {
        $user = $this->makeUser();
        $user->update(['password' => 'ganti-456', 'name' => 'Nama Baru']);
        $user->delete();
        $rows = AuditLog::where('model_type', User::class)->where('model_id', $user->id)->get();
        $this->assertGreaterThanOrEqual(3, $rows->count());
        $this->assertStringNotContainsString('$2y$', $rows->toJson());

        $restorer = $this->makeUser();
        foreach (['menu_master', 'feature_audit_restore'] as $key) {
            $restorer->permissionsList()->create(['permission_key' => $key, 'is_enabled' => true]);
        }
        $deleteLog = $rows->firstWhere('action', 'DELETE');
        $this->actingAs($restorer)->post("/master/audit/{$deleteLog->id}/restore")->assertSessionHas('error');
        $this->assertNull(User::where('username', $user->username)->first());

        $this->actingAs($this->makeUser(['role' => 'admin']))->post("/master/audit/{$deleteLog->id}/restore")->assertSessionHas('success');
        $this->assertNotNull(User::where('username', $user->username)->first());
    }

    public function test_deactivated_session_is_closed_and_login_is_throttled(): void
    {
        $this->actingAs($this->makeUser(['is_active' => false]))->get('/profil')->assertRedirect('/login');
        $this->assertGuest();
        foreach (range(1, 5) as $i) {
            $this->post('/login', ['login' => 'admin', 'password' => 'tebakan-salah'])->assertRedirect();
        }
        $this->post('/login', ['login' => 'admin', 'password' => 'tebakan-salah'])->assertStatus(429);
        $log = $this->securityLog();
        foreach (['AKUN_NONAKTIF', 'LOGIN_GAGAL', '"status":429'] as $expected) {
            $this->assertStringContainsString($expected, $log);
        }
        $this->assertStringNotContainsString('tebakan-salah', $log);
    }

    public function test_login_page_records_gps_without_login(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('lokasi'), false);
        $this->post('/lokasi', ['gps' => '-6.200000,106.816666,12'])->assertNoContent();
        $this->assertStringContainsString('BUKA_LOGIN', $this->securityLog());
        $this->assertStringContainsString('"gps":"-6.200000,106.816666,12"', $this->securityLog());
    }

    public function test_login_records_gps_and_ignores_invalid_value(): void
    {
        $login = ['login' => $this->makeUser(['role' => 'admin'])->username, 'password' => 'rahasia-123'];

        $this->post('/login', $login + ['gps' => '-6.200000,106.816666,12']);
        $this->assertAuthenticated();
        $this->assertStringContainsString('LOGIN_BERHASIL {"user":"' . $login['login'] . '"', $this->securityLog());
        $this->assertStringContainsString('"gps":"-6.200000,106.816666,12"', $this->securityLog());

        auth()->logout();
        $this->post('/login', ['password' => 'salah', 'gps' => '<b>palsu</b>'] + $login);
        $this->assertStringContainsString('LOGIN_GAGAL', $this->securityLog());
        $this->assertStringNotContainsString('palsu', $this->securityLog());
        $this->assertStringNotContainsString('rahasia-123', $this->securityLog());
    }
}
