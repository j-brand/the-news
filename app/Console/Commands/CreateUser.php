<?php

namespace App\Console\Commands;

use App\Actions\Fortify\CreateNewUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('app:create-user {--name=} {--email=} {--admin : Grant access to Horizon and global admin areas}')]
#[Description('Benutzer anlegen (die öffentliche Registrierung ist deaktiviert)')]
class CreateUser extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CreateNewUser $creator): int
    {
        $name = $this->stringOption('name') ?? text('Name', required: true);
        $email = $this->stringOption('email') ?? text('E-Mail', required: true);
        $password = password('Passwort', required: true);

        try {
            $user = $creator->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'password_confirmation' => $password,
            ]);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        // Created from the console by the operator, so the address is trusted.
        $user->forceFill([
            'email_verified_at' => now(),
            'is_admin' => (bool) $this->option('admin'),
        ])->save();

        $this->components->info("Benutzer {$user->email} angelegt.");

        return self::SUCCESS;
    }

    private function stringOption(string $key): ?string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
