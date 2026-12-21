<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Two-factor login with an authenticator app (TOTP) and recovery codes. */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        $this->user = User::create(['email' => 'u@t.t', 'password' => 'Secret123!', 'role' => 'manager', 'first_name' => 'U']);
    }

    private function login(string $password = 'Secret123!')
    {
        return $this->postJson('/api/v1/auth/login', ['email' => 'u@t.t', 'password' => $password]);
    }

    /** Turn it on through the API, as the profile page does. @return array{0:string,1:string[]} secret, recovery codes */
    private function enable(): array
    {
        $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/setup', ['password' => 'wrong'])->assertStatus(422);
        $setup = $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/setup', ['password' => 'Secret123!'])->assertOk()->json();
        $this->assertStringStartsWith('otpauth://totp/', $setup['uri']);
        $this->assertStringContainsString('<svg', $setup['qr_svg']);
        $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $this->assertFalse($this->user->fresh()->hasTwoFactor());
        $codes = $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::code($setup['secret'], Totp::step())])
            ->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->app['auth']->forgetGuards();

        return [$setup['secret'], $codes];
    }

    public function test_codes_match_the_rfc_6238_test_vector(): void
    {
        // RFC 6238 appendix B, SHA-1, secret "12345678901234567890": 94287082 at T=59s, 6 digits → 287082.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', Totp::code($secret, Totp::step(59)));
        $this->assertSame('081804', Totp::code($secret, Totp::step(1111111109)));
        $this->assertSame(1, Totp::verify($secret, '287 082', null, 59 + 30));     // one step of clock drift
        $this->assertNull(Totp::verify($secret, '287082', null, 59 + 90));
        $this->assertNull(Totp::verify($secret, '287082', 1, 59));                  // already used
        $this->assertSame(32, strlen(Totp::newSecret()));
    }

    public function test_login_needs_the_code_once_enabled(): void
    {
        $this->login()->assertOk()->assertJsonStructure(['access', 'refresh']);
        [$secret] = $this->enable();

        $this->assertNotNull(DB::table('users')->where('email', 'u@t.t')->value('two_factor_secret'));
        $this->assertStringNotContainsString($secret, (string) DB::table('users')->where('email', 'u@t.t')->value('two_factor_secret'));   // encrypted at rest

        $this->travel(31)->seconds();                                               // the setup code was used already
        $step1 = $this->login()->assertOk()->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('access')->json('challenge');
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $step1, 'code' => '123456'])->assertStatus(422);
        $code = Totp::code($secret, Totp::step());
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $step1, 'code' => $code])->assertOk()->assertJsonStructure(['access', 'refresh']);
        // The same code cannot be replayed.
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $this->login()->json('challenge'), 'code' => $code])->assertStatus(422);
        $this->travel(61)->seconds();                                               // past the 10-per-minute route limit
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => 'forged', 'code' => $code])->assertStatus(401);
        $this->login('bad')->assertStatus(401)->assertJsonMissingPath('challenge');

        $ticket = $this->login()->json('challenge');
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $ticket, 'code' => Totp::code($secret, Totp::step())])->assertStatus(401);
        $this->assertTrue($this->actingAs($this->user, 'api')->getJson('/api/v1/auth/me')->json('two_factor_enabled'));
    }

    public function test_recovery_code_works_once(): void
    {
        [, $codes] = $this->enable();
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $this->login()->json('challenge'), 'recovery_code' => strtolower($codes[0])])
            ->assertOk()->assertJsonStructure(['access']);
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $this->login()->json('challenge'), 'recovery_code' => $codes[0]])->assertStatus(422);
        $this->assertSame(7, $this->actingAs($this->user->fresh(), 'api')->getJson('/api/v1/auth/two-factor')->json('recovery_codes_left'));
    }

    public function test_wrong_codes_lock_the_second_step(): void
    {
        [$secret] = $this->enable();
        $ticket = $this->login()->json('challenge');
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $ticket, 'code' => '000000'])->assertStatus(422);
        }
        $this->travel(31)->seconds();
        $this->postJson('/api/v1/auth/two-factor-challenge', ['challenge' => $ticket, 'code' => Totp::code($secret, Totp::step())])->assertStatus(429);
    }

    public function test_user_can_disable_and_admin_can_reset(): void
    {
        $this->enable();
        $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/disable', ['password' => 'nope'])->assertStatus(422);
        $this->actingAs($this->user, 'api')->postJson('/api/v1/auth/two-factor/disable', ['password' => 'Secret123!'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->login()->assertOk()->assertJsonStructure(['access']);

        $this->enable();
        $admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->actingAs($this->user, 'api')->postJson("/api/v1/users/{$this->user->id}/two-factor/reset")->assertForbidden();
        $this->actingAs($admin, 'api')->postJson("/api/v1/users/{$this->user->id}/two-factor/reset")->assertOk();
        $this->assertFalse($this->user->fresh()->hasTwoFactor());
    }

    public function test_secrets_never_leave_in_user_payloads(): void
    {
        $this->enable();
        $admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $json = json_encode($this->actingAs($admin, 'api')->getJson('/api/v1/users')->json());
        $this->assertStringNotContainsString('two_factor_secret', $json);
        $this->assertStringNotContainsString('recovery', $json);
    }
}
