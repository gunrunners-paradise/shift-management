<?php

namespace Tests\Feature;

use App\Models\PendingSignupRequest;
use App\Models\SignupSetting;
use App\Models\User;
use App\Services\SignupService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordLengthPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_PASSWORD = 'Existing-long-password-kept-unchanged-93';

    #[DataProvider('newPasswordScenarios')]
    public function test_new_password_limits_apply_to_every_http_password_selection_workflow(string $workflow, string $password, bool $valid): void
    {
        $manager = User::factory()->manager()->create();
        $target = User::factory()->create([
            'role' => str_ends_with($workflow, 'manager') ? 'manager' : 'worker',
            'password' => self::LEGACY_PASSWORD,
        ]);
        $oldHash = $target->password;
        $attributes = ['password' => $password, 'password_confirmation' => $password];

        if (str_starts_with($workflow, 'signup')) {
            $role = str_ends_with($workflow, 'manager') ? 'manager' : 'worker';
            SignupSetting::whereKey($role)->update(['is_enabled' => true]);
            $attributes += $this->accountFields();
            $response = $this->postJson(route('signup.store', $role), $attributes);
        } elseif (str_starts_with($workflow, 'create')) {
            $attributes += $this->accountFields();
            $attributes['role'] = str_ends_with($workflow, 'manager') ? 'manager' : 'worker';
            $response = $this->actingAs($manager)->postJson(route('admin.users.store'), $attributes);
        } elseif (str_starts_with($workflow, 'profile')) {
            // An existing password above 20 characters must still verify.
            $attributes['current_password'] = self::LEGACY_PASSWORD;
            $response = $this->actingAs($target)->putJson(route('profile.password.update'), $attributes);
        } else {
            $response = $this->actingAs($manager)->patchJson(route('admin.users.password.update', $target), $attributes);
        }

        if (! $valid) {
            $response->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->assertSame($oldHash, $target->fresh()->password);
            $this->assertDatabaseMissing('users', ['username' => 'policy.new.account']);
            $this->assertDatabaseCount('pending_signup_requests', 0);

            return;
        }

        $response->assertRedirect();
        if (str_starts_with($workflow, 'signup')) {
            $storedHash = PendingSignupRequest::where('username', 'policy.new.account')->sole()->password;
        } elseif (str_starts_with($workflow, 'create')) {
            $storedHash = User::where('username', 'policy.new.account')->sole()->password;
        } else {
            $storedHash = $target->fresh()->password;
        }

        $this->assertTrue(Hash::check($password, $storedHash));
        $this->assertNotSame($password, $storedHash);
    }

    public static function newPasswordScenarios(): array
    {
        $scenarios = [];
        $boundaries = [
            'eight ASCII characters' => ['Abcd1234', true],
            'twenty ASCII characters' => [str_repeat('a', 20), true],
            'eight Hebrew characters' => [str_repeat('א', 8), true],
            'twenty Hebrew characters' => [str_repeat('א', 20), true],
            'literal boundary whitespace' => ['  abcd  ', true],
            // PHP identifies these short strings as hashes despite their being
            // valid literal passwords. Every input workflow must hash them.
            'literal Argon2i-looking password' => ['$argon2i$', true],
            'literal Argon2id-looking password' => ['$argon2id$', true],
            'literal Argon2id version header' => ['$argon2id$v=19$', true],
            'seven characters' => ['Abcd123', false],
            'twenty-one characters' => [str_repeat('a', 21), false],
            'twenty-one Hebrew characters' => [str_repeat('א', 21), false],
            'under twenty characters but above bcrypt byte limit' => [str_repeat("\u{1F512}", 19), false],
        ];

        foreach (['signup_worker', 'signup_manager', 'create_worker', 'create_manager', 'profile_worker', 'profile_manager', 'reset_worker', 'reset_manager'] as $workflow) {
            foreach ($boundaries as $name => [$password, $valid]) {
                $scenarios[$workflow.' / '.$name] = [$workflow, $password, $valid];
            }
        }

        return $scenarios;
    }

    #[DataProvider('legacyPasswords')]
    public function test_existing_passwords_keep_working_without_changing_their_hash(string $role, string $password): void
    {
        $user = User::factory()->create(['role' => $role, 'password' => $password])->refresh();
        $originalHash = $user->password;
        $originalVersion = $user->session_version;

        $this->post(route('login.store'), ['username' => $user->username, 'password' => $password])
            ->assertSessionHasNoErrors()->assertRedirect(route($user->homeRoute()));
        $this->get(route('profile.edit'))->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertSame($originalVersion, $user->fresh()->session_version);
    }

    public static function legacyPasswords(): array
    {
        $scenarios = [];
        foreach (['worker', 'manager'] as $role) {
            foreach (['short legacy' => 'old1234', 'long legacy' => self::LEGACY_PASSWORD, '72-byte ASCII legacy' => str_repeat('a', 72), '72-byte Hebrew legacy' => str_repeat('א', 36)] as $name => $password) {
                $scenarios[$role.' / '.$name] = [$role, $password];
            }
        }

        return $scenarios;
    }

    #[DataProvider('roles')]
    public function test_legacy_pending_requests_are_approved_with_the_original_long_password(string $role): void
    {
        $manager = User::factory()->manager()->create();
        $hash = Hash::make(self::LEGACY_PASSWORD);
        PendingSignupRequest::create($this->accountFields() + ['role' => $role, 'password' => $hash]);
        $service = app(SignupService::class);
        $review = $service->review($manager, 'approve');

        $service->process($manager, $review['token']);

        $account = User::where('username', 'policy.new.account')->sole();
        $this->assertSame($hash, $account->password);
        $this->assertDatabaseCount('pending_signup_requests', 0);
        $this->post(route('login.store'), ['username' => $account->username, 'password' => self::LEGACY_PASSWORD])
            ->assertSessionHasNoErrors()->assertRedirect(route($account->homeRoute()));
    }

    public static function roles(): array
    {
        return ['worker' => ['worker'], 'manager' => ['manager']];
    }

    #[DataProvider('formPages')]
    public function test_rendered_new_password_forms_show_the_same_limits_without_restricting_existing_passwords(?string $role, string $routeName, array $parameters): void
    {
        SignupSetting::query()->update(['is_enabled' => true]);
        if ($role !== null) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            // Ensure the manager dashboard also renders another account's reset form.
            User::factory()->create();
        }

        $response = $this->get(route($routeName, $parameters))->assertOk()
            ->assertSee('הסיסמה חייבת להכיל בין 8 ל-20 תווים.')
            ->assertDontSee('72 בתים')->assertDontSee('לפחות 12 תווים');
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($document);
        $newFields = $xpath->query('//input[@type="password" and @autocomplete="new-password"]');
        $this->assertGreaterThanOrEqual(2, $newFields->length);

        foreach ($newFields as $field) {
            $this->assertSame('8', $field->getAttribute('minlength'));
            $this->assertSame('20', $field->getAttribute('maxlength'));
            $this->assertFalse($field->hasAttribute('value'));
        }

        foreach ($xpath->query('//input[@autocomplete="current-password"]') as $field) {
            $this->assertFalse($field->hasAttribute('minlength'));
            $this->assertNotSame('20', $field->getAttribute('maxlength'));
        }
    }

    public static function formPages(): array
    {
        return [
            'worker signup' => [null, 'signup.create', ['signupRole' => 'worker']],
            'manager signup' => [null, 'signup.create', ['signupRole' => 'manager']],
            'worker profile' => ['worker', 'profile.edit', []],
            'manager profile' => ['manager', 'profile.edit', []],
            'account creation and inline resets' => ['manager', 'admin.users.index', []],
        ];
    }

    #[DataProvider('cliPasswords')]
    public function test_cli_first_manager_setup_enforces_the_new_password_boundaries(string $password, bool $valid): void
    {
        $command = $this->artisan('app:create-manager')
            ->expectsQuestion('Username', 'policy.manager')
            ->expectsQuestion('First name', 'בדיקה')
            ->expectsQuestion('Last name', 'חשבון')
            ->expectsChoice('Gender', 'other', ['female', 'male', 'other'])
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm password', $password)
            ->doesntExpectOutputToContain($password);
        $command->assertExitCode($valid ? 0 : 1)->run();

        if ($valid) {
            $this->assertTrue(Hash::check($password, User::query()->sole()->password));
        } else {
            $this->assertDatabaseCount('users', 0);
        }
    }

    #[DataProvider('cliPasswords')]
    public function test_cli_importer_enforces_the_new_password_boundaries_without_partial_creation(string $password, bool $valid): void
    {
        $path = tempnam(sys_get_temp_dir(), 'password-policy-csv-');
        $stream = fopen($path, 'wb');
        fputcsv($stream, ['username', 'first_name', 'last_name', 'gender', 'password'], ',', '"', '');
        fputcsv($stream, ['policy.imported', 'בדיקה', 'חשבון', 'other', $password], ',', '"', '');
        fclose($stream);

        try {
            $command = $this->artisan('app:import-workers', ['path' => $path])
                ->doesntExpectOutputToContain($password);
            $command->assertExitCode($valid ? 0 : 1)->run();
            if ($valid) {
                $this->assertTrue(Hash::check($password, User::query()->sole()->password));
            } else {
                $this->assertDatabaseCount('users', 0);
            }
        } finally {
            unlink($path);
        }
    }

    public static function cliPasswords(): array
    {
        return [
            'eight characters' => ['Abcd1234', true],
            'twenty characters' => [str_repeat('a', 20), true],
            'twenty Hebrew characters' => [str_repeat('א', 20), true],
            'literal Argon2i-looking password' => ['$argon2i$', true],
            'literal Argon2id-looking password' => ['$argon2id$', true],
            'literal Argon2id version header' => ['$argon2id$v=19$', true],
            'seven characters' => ['Abcd123', false],
            'twenty-one characters' => [str_repeat('a', 21), false],
        ];
    }

    private function accountFields(): array
    {
        return [
            'username' => 'policy.new.account', 'first_name' => 'בדיקה',
            'last_name' => 'סיסמה', 'gender' => 'other',
        ];
    }
}
