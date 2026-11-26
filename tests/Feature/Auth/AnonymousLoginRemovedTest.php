<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AnonymousLoginRemovedTest extends TestCase
{
    use RefreshDatabase;

    public function test_route_list_has_no_anonymous_register_entry(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();

        $this->assertFalse(Route::has('users.auth.register'));
        $this->assertNotContains('api/users/register', $uris->all());
    }

    public function test_user_id_as_bearer_token_on_protected_api_gets_401(): void
    {
        $user = User::factory()->create();

        $this->withHeader('Authorization', "Bearer {$user->id}")
            ->getJson('/api/users/self')
            ->assertUnauthorized();
    }
}
