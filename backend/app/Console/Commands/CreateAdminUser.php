<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Console\Command;

class CreateAdminUser extends Command
{
    protected $signature = 'bn:admin {username : login name} {--name=Administrator} {--password= : leave empty to be asked} {--reset : reset password of an existing user}';

    protected $description = 'Create the Better Nginx administrator (or reset its password)';

    public function handle()
    {
        $username = $this->argument('username');
        $user = User::where('username', $username)->first();

        if ($user && ! $this->option('reset')) {
            $this->error("User {$username} already exists. Use --reset to set a new password.");
            return self::FAILURE;
        }

        // v1 = single admin. the installer runs this once, refuse a second account
        if (! $user && User::count() > 0) {
            $this->error('An administrator already exists. Better Nginx 1.0 supports a single admin account.');
            return self::FAILURE;
        }

        $password = $this->option('password') ?: $this->secret('Password (min 10 chars)');
        if (strlen((string) $password) < 10) {
            $this->error('Password must be at least 10 characters.');
            return self::FAILURE;
        }

        if (! $user) {
            $user = new User();
            $user->username = $username;
            $user->name = $this->option('name');
            $user->role = 'admin';
        }
        $user->password = $password;
        $user->password_changed_at = now();
        $user->failed_attempts = 0;
        $user->locked_until = null;
        $user->save();

        Audit::record($this->option('reset') ? 'auth.password_reset_cli' : 'auth.admin_created', $user, [], 'success', $user->id);

        $this->info("Administrator {$username} is ready.");
        return self::SUCCESS;
    }
}
