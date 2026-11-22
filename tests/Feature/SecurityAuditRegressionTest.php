<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SecurityAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Synthetic-audit-password-93';

    public function test_login_rejects_a_nul_suffix_instead_of_authenticating_its_bcrypt_prefix(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        // PHP's bcrypt verifier ignores a NUL and everything following it.
        // Validation must reject this different submitted credential first.
        $this->post(route('login.store'), [
            'username' => $user->username,
            'password' => self::PASSWORD."\0ignored-suffix",
        ])->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertNull(session('_old_input.password'));
    }

    #[DataProvider('passwordFields')]
    public function test_profile_rejects_nul_bytes_before_verifying_or_hashing_passwords(string $field): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $originalHash = $user->password;
        $attributes = [
            'current_password' => self::PASSWORD,
            'password' => 'Synthetic-replacement-password-84',
            'password_confirmation' => 'Synthetic-replacement-password-84',
        ];
        $attributes[$field] .= "\0ignored-suffix";

        if ($field === 'password') {
            $attributes['password_confirmation'] = $attributes['password'];
        }

        $this->actingAs($user)->put(route('profile.password.update'), $attributes)
            ->assertSessionHasErrors($field);

        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertNull(session('_old_input.'.$field));
    }

    public static function passwordFields(): array
    {
        return [
            'current password cannot be a bcrypt prefix alias' => ['current_password'],
            'new password cannot crash bcrypt hashing' => ['password'],
        ];
    }

    #[DataProvider('accountRoles')]
    public function test_manager_account_creation_rejects_nul_passwords_without_creating_an_account(string $role): void
    {
        $manager = User::factory()->manager()->create();
        $password = "Synthetic-new-password\0suffix";

        $this->actingAs($manager)->post(route('admin.users.store'), [
            'username' => 'audit.new.account', 'first_name' => 'בדיקה', 'last_name' => 'חשבון',
            'gender' => 'other', 'role' => $role,
            'password' => $password, 'password_confirmation' => $password,
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['username' => 'audit.new.account']);
        $this->assertNull(session('_old_input.password'));
    }

    public static function accountRoles(): array
    {
        return ['worker' => ['worker'], 'manager' => ['manager']];
    }

    #[DataProvider('earlyResponses')]
    public function test_security_headers_cover_responses_that_do_not_reach_the_controller(?string $role, string $path, int $status): void
    {
        if ($role !== null) {
            $this->actingAs(User::factory()->create(['role' => $role]));
        }

        $response = $this->get($path)->assertStatus($status);

        $this->assertSecurityHeaders($response);
    }

    public static function earlyResponses(): array
    {
        return [
            'unmatched path' => [null, '/audit-unmatched-path', 404],
            'wrong HTTP method' => [null, '/logout', 405],
            'guest authentication redirect' => [null, '/worker', 302],
            'worker denied manager access' => ['worker', '/admin', 403],
            'manager denied worker access' => ['manager', '/worker', 403],
            'guest middleware redirect for signed-in worker' => ['worker', '/login', 302],
            'health endpoint outside the web group' => [null, '/up', 200],
        ];
    }

    public function test_inactive_account_redirect_keeps_security_headers_and_ends_authentication(): void
    {
        $user = User::factory()->inactive()->create();

        $response = $this->actingAs($user)->get(route('worker.home'))->assertRedirect(route('login'));

        $this->assertSecurityHeaders($response);
        $this->assertGuest();
    }

    public function test_missing_csrf_token_returns_the_same_419_with_security_headers(): void
    {
        $this->app->bind(PreventRequestForgery::class, AuditEnforcedRequestForgeryProtection::class);
        $this->withSession(['_token' => 'synthetic-session-token']);

        $response = $this->post(route('login.store'), [
            'username' => 'audit.worker', 'password' => self::PASSWORD,
        ])->assertStatus(419);

        $this->assertSecurityHeaders($response);
        $this->assertGuest();
    }

    public function test_json_authentication_and_validation_errors_keep_their_status_and_security_headers(): void
    {
        $unauthenticated = $this->getJson(route('worker.today'))->assertUnauthorized();
        $invalid = $this->postJson(route('login.store'), [])->assertUnprocessable();

        $this->assertSecurityHeaders($unauthenticated);
        $this->assertSecurityHeaders($invalid);
    }

    public function test_generic_server_errors_still_have_security_headers_without_internal_details(): void
    {
        config(['app.debug' => false]);
        Route::get('/audit-error-probe', function (): never {
            throw new RuntimeException('Synthetic-private-audit-diagnostic');
        });

        $response = $this->get('/audit-error-probe')->assertStatus(500)
            ->assertDontSee('Synthetic-private-audit-diagnostic');

        $this->assertSecurityHeaders($response);
    }

    private function assertSecurityHeaders(TestResponse $response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'same-origin');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }
}

/** Exercise the real CSRF rejection instead of Laravel's normal test bypass. */
class AuditEnforcedRequestForgeryProtection extends PreventRequestForgery
{
    protected function runningUnitTests()
    {
        return false;
    }
}
