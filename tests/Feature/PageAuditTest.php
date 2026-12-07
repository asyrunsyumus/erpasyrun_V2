<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit: setiap menu yang tampil untuk sebuah peran harus bisa dibuka (bukan 404/500), dan menu lain ditolak rapi. */
class PageAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_menu_item_opens_for_each_role()
    {
        foreach (Role::cases() as $role) {
            $user = User::factory()->role($role)->create();
            foreach (Navigation::for($user) as $item) {
                $this->actingAs($user)->get($item['path'])->assertOk("{$role->value} gagal membuka {$item['path']}");
            }
        }
    }

    public function test_pages_outside_the_role_are_forbidden_not_missing()
    {
        foreach (Role::cases() as $role) {
            $user = User::factory()->role($role)->create();
            $allowed = array_column(Navigation::for($user), 'path');
            foreach (Navigation::modules() as $m) {
                if (in_array($m['path'], $allowed, true)) {
                    continue;
                }
                $this->actingAs($user)->get($m['path'])->assertForbidden("{$role->value} seharusnya 403 di {$m['path']}");
            }
        }
    }

    public function test_every_named_get_route_without_parameters_is_reachable_for_owner()
    {
        $owner = User::factory()->role(Role::Owner)->create();
        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{') || ! $route->getName()) {
                continue;
            }
            if (in_array($route->uri(), ['up', 'storage/{path}'], true) || str_starts_with($route->uri(), 'login') || str_starts_with($route->uri(), 'register') || str_contains($route->uri(), 'password') || str_contains($route->uri(), 'verify') || str_contains($route->uri(), 'two-factor')) {
                continue;
            }
            $status = $this->actingAs($owner)->get('/'.$route->uri())->getStatusCode();
            $this->assertContains($status, [200, 302, 403], "Owner: /{$route->uri()} → {$status}");
        }
    }
}
