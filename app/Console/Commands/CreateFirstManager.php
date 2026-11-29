<?php

namespace App\Console\Commands;

use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use App\Services\AccountManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateFirstManager extends Command
{
    protected $signature = 'app:create-manager';

    protected $description = 'Interactively create a manager when no manager is active';

    /**
     * Read the password with echo disabled, validate, and explicitly hash in the service.
     * No password argument, terminal output, fixture, or log contains plaintext.
     */
    public function handle(AccountManagementService $accounts): int
    {
        $activeManagers = User::activeManagers()->orderBy('id');
        $existingManager = $activeManagers->first();

        if ($existingManager !== null) {
            $this->showSignInInstructions($existingManager);

            return self::SUCCESS;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Run php artisan app:create-manager in an interactive terminal.');

            return self::FAILURE;
        }

        $attributes = [
            'username' => Str::lower(trim((string) $this->ask('Username'))),
            'first_name' => trim((string) $this->ask('First name')),
            'last_name' => trim((string) $this->ask('Last name')),
            'gender' => $this->choice('Gender', ['female', 'male', 'other'], 'other'),
            'role' => 'manager',
            // Refuse an unhidden fallback on terminals without secure input.
            'password' => $this->secret('Password', false),
            'password_confirmation' => $this->secret('Confirm password', false),
        ];

        try {
            $validated = Validator::make($attributes, (new StoreUserRequest)->rules())->validate();
            $manager = $accounts->bootstrap($validated);
        } catch (ValidationException $exception) {
            // Another setup may already have created the submitted username.
            $manager = $activeManagers->first();
            if ($manager === null) {
                foreach ($exception->validator->errors()->all() as $message) {
                    $this->error($message);
                }

                return self::FAILURE;
            }
        }

        // A null result means another operator won the locked creation check.
        $this->showSignInInstructions($manager ?? $activeManagers->firstOrFail());

        return self::SUCCESS;
    }

    private function showSignInInstructions(User $manager): void
    {
        $this->info($manager->wasRecentlyCreated ? 'Active manager created successfully.' : 'An active manager already exists.');
        $this->line('Username: '.$manager->username);
        $this->line('Role: manager');
        $this->line('Login URL: '.rtrim(config('app.url'), '/').'/login');
        $this->line("Open the login URL and sign in with this account's password.");
        $this->line('Passwords are never printed. Additional accounts are created on the manager dashboard.');
    }
}
