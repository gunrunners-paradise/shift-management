<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstManagerSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_can_choose_the_first_managers_credentials_and_sign_in(): void
    {
        config(['app.url' => 'https://attendance.example.test']);
        $password = 'Operator-pass-93';

        $this->enterManagerDetails('chosen.manager', $password)
            ->expectsOutputToContain('chosen.manager')
            ->expectsOutputToContain('manager')
            ->expectsOutputToContain('https://attendance.example.test/login')
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $manager = User::query()->sole();
        $this->assertSame('chosen.manager', $manager->username);
        $this->assertSame('manager', $manager->role);
        $this->assertTrue($manager->is_active);
        $this->assertTrue(Hash::check($password, $manager->password));

        $this->post(route('login.store'), [
            'username' => 'chosen.manager',
            'password' => $password,
        ])->assertRedirect(route('admin.users.index'));
        $this->assertAuthenticatedAs($manager);
    }

    public function test_repeating_setup_displays_the_oldest_active_manager_without_prompting_or_changing_accounts(): void
    {
        $inactive = User::factory()->manager()->inactive()->create();
        $manager = User::factory()->manager()->create([
            'username' => 'existing.manager',
            'password' => 'Existing-chosen-test-password-93',
        ]);
        $laterManager = User::factory()->manager()->create();
        $originalManagers = User::orderBy('id')->get()->map->getRawOriginal()->all();

        // No question expectations: an existing manager must be detected before prompting.
        $this->artisan('app:create-manager')
            ->expectsOutputToContain('An active manager already exists.')
            ->expectsOutputToContain('Username: '.$manager->username)
            ->doesntExpectOutputToContain($inactive->username)
            ->doesntExpectOutputToContain($laterManager->username)
            ->assertSuccessful();

        $this->assertSame($originalManagers, User::orderBy('id')->get()->map->getRawOriginal()->all());
    }

    public function test_recovery_creates_a_new_manager_who_can_sign_in_and_preserves_inactive_accounts(): void
    {
        User::factory()->manager()->inactive()->count(2)->create();
        User::factory()->create();
        $originalAccounts = User::orderBy('id')->get()->map->getRawOriginal()->all();
        $password = 'Recovery-pass-93';

        $this->enterManagerDetails('recovered.manager', $password)
            ->expectsOutputToContain('Active manager created successfully.')
            ->expectsOutputToContain('Username: recovered.manager')
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $this->artisan('app:create-manager')
            ->expectsOutputToContain('An active manager already exists.')
            ->expectsOutputToContain('Username: recovered.manager')
            ->assertSuccessful();

        $manager = User::activeManagers()->sole();
        $this->assertSame('recovered.manager', $manager->username);
        $this->assertDatabaseCount('users', 4);
        $this->assertSame($originalAccounts, User::whereKeyNot($manager->id)->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->post(route('login.store'), ['username' => $manager->username, 'password' => $password])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));
        $this->assertAuthenticatedAs($manager);
    }

    #[DataProvider('occupiedUsernames')]
    public function test_recovery_requires_a_username_available_across_existing_accounts(string $role, bool $active): void
    {
        $existing = User::factory()->create(['username' => 'taken.name', 'role' => $role, 'is_active' => $active])->refresh();
        $original = $existing->getRawOriginal();

        $this->enterManagerDetails(' TAKEN.NAME ', 'Recovery-pass-93')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertSame($original, $existing->fresh()->getRawOriginal());
    }

    public static function occupiedUsernames(): array
    {
        return ['inactive manager' => ['manager', false], 'active worker' => ['worker', true]];
    }

    #[DataProvider('concurrentUsernames')]
    public function test_setup_reports_the_manager_created_while_the_operator_was_answering_prompts(string $submittedUsername): void
    {
        $inactive = User::factory()->manager()->inactive()->create();
        $winnerUsername = 'concurrent.manager';
        $winnerPassword = 'Other-operator-93';
        $lookupFinished = false;
        DB::listen(function (QueryExecuted $query) use (&$lookupFinished, $winnerUsername, $winnerPassword): void {
            if ($lookupFinished || ! str_contains($query->sql, 'from `users`')) {
                return;
            }

            // The initial SELECT already saw zero active managers. Make the
            // other operator's account visible before this command validates.
            $lookupFinished = true;
            User::factory()->manager()->create(['username' => $winnerUsername, 'password' => $winnerPassword]);
        });

        $this->enterManagerDetails($submittedUsername, 'Local-operator-84')
            ->expectsOutputToContain('An active manager already exists.')
            ->expectsOutputToContain('Username: '.$winnerUsername)
            ->doesntExpectOutputToContain($inactive->username)
            ->assertSuccessful();

        $this->assertDatabaseCount('users', 2);
        $this->assertTrue(Hash::check($winnerPassword, User::activeManagers()->sole()->password));
    }

    public static function concurrentUsernames(): array
    {
        return ['different usernames' => ['local.manager'], 'same username' => ['concurrent.manager']];
    }

    public function test_first_manager_password_must_be_confirmed(): void
    {
        $this->artisan('app:create-manager')
            ->expectsQuestion('Username', 'chosen.manager')
            ->expectsQuestion('First name', 'רחל')
            ->expectsQuestion('Last name', 'לוי')
            ->expectsChoice('Gender', 'other', ['female', 'male', 'other'])
            ->expectsQuestion('Password', 'Operator-pass-93')
            ->expectsQuestion('Confirm password', 'Different-pass-93')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    private function enterManagerDetails(string $username, string $password): PendingCommand
    {
        return $this->artisan('app:create-manager')
            ->expectsQuestion('Username', $username)
            ->expectsQuestion('First name', 'רחל')
            ->expectsQuestion('Last name', 'לוי')
            ->expectsChoice('Gender', 'female', ['female', 'male', 'other'])
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm password', $password);
    }
}
