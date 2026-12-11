<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        User::factory()->create();
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'username' => $user->username,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'username' => $user->username,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors([
            'username' => 'ユーザー名またはパスワードが正しくありません。',
        ]);
    }

    public function test_invalid_usernames_are_rejected_before_authentication(): void
    {
        Event::fake([Attempting::class]);

        foreach (["admin\u{FE0F}", "ad\u{0301}min", 'ab', str_repeat('a', 81), ['admin']] as $username) {
            $this->postJson('/login', [
                'username' => $username,
                'password' => 'password',
            ])->assertUnprocessable()->assertJsonValidationErrors('username');
            Event::assertNotDispatched(Attempting::class);
        }

        $this->assertGuest();
    }

    public function test_login_is_limited_to_five_attempts_per_username_and_ip_regardless_of_case(): void
    {
        $user = User::factory()->create(['username' => 'Admin_1-X']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', [
                'username' => $attempt % 2 === 0 ? $user->username : strtolower($user->username),
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $credentials = ['username' => $user->username, 'password' => 'password'];
        $this->postJson('/login', $credentials)->assertTooManyRequests();
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post('/login', $credentials)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_login_is_limited_per_ip_even_when_usernames_change(): void
    {
        $user = User::factory()->create(['username' => 'admin']);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/login', [
                'username' => 'other'.$attempt,
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $credentials = ['username' => $user->username, 'password' => 'password'];
        $this->postJson('/login', $credentials)->assertTooManyRequests();
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->post('/login', $credentials)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_private_history_is_encrypted_and_logout_clears_it_on_the_login_page(): void
    {
        $dashboard = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();
        $this->assertTrue($dashboard->viewData('page')['encryptHistory']);

        $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $dashboard->viewData('page')['version'] ?? '',
        ]);
        $this->get('/results')->assertOk()
            ->assertJsonPath('encryptHistory', true)
            ->assertJsonPath('clearHistory', false);

        $this->followingRedirects()->post('/logout')->assertOk()
            ->assertJsonPath('component', 'auth/login')
            ->assertJsonPath('clearHistory', true)
            ->assertJsonPath('props.auth.user', null);
        $this->assertGuest();
    }
}
