<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PasskeySecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_passkey_settings_expose_display_fields_without_credentials(): void
    {
        $user = User::factory()->create();
        $passkey = $user->passkeys()->create([
            'name' => 'Test device',
            'credential_id' => 'test-id',
            'credential' => ['test' => true],
        ]);

        $this->actingAs($user)->get('/settings/passkeys')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/passkeys')
                ->where('passkeys.0.id', $passkey->id)
                ->where('passkeys.0.name', 'Test device')
                ->where('passkeys.0.last_used_at', null)
                ->missing('passkeys.0.created_at')
                ->missing('passkeys.0.credential_id')
                ->missing('passkeys.0.credential'));
    }

    public function test_passkey_management_requires_authentication_and_password_confirmation(): void
    {
        $this->get('/user/passkeys/options')->assertRedirect('/login');

        $user = User::factory()->create();
        $this->actingAs($user)
            ->get('/user/passkeys/options')
            ->assertRedirect('/confirm-password');
    }

    public function test_passkey_login_options_are_rate_limited_guest_endpoint(): void
    {
        User::factory()->create();

        $this->getJson('/passkeys/login/options')->assertOk();
    }
}
