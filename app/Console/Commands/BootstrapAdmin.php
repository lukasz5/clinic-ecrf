<?php

namespace App\Console\Commands;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class BootstrapAdmin extends Command
{
    protected $signature = 'clinic:bootstrap-admin {email} {--name=} {--tenant=} {--tenant-name=}';

    protected $description = 'Create the first tenant and tenant administrator without a default password.';

    public function handle(): int
    {
        $email = strtolower((string) $this->argument('email'));
        $tenantSlug = (string) ($this->option('tenant') ?: 'default-clinical-tenant');
        $tenantName = (string) ($this->option('tenant-name') ?: 'Clinical Research Organization');
        $name = (string) ($this->option('name') ?: $this->ask('Administrator name'));
        $password = (string) $this->secret('Password (min. 14 chars, mixed case, number and symbol)');

        $validator = Validator::make(compact('email', 'name', 'password'), [
            'email' => ['required', 'email', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', Password::min(14)->mixedCase()->numbers()->symbols()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $tenant = Tenant::query()->firstOrCreate(['slug' => $tenantSlug], [
            'uuid' => (string) Str::uuid(), 'name' => $tenantName, 'status' => 'active',
        ]);
        User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->info('Tenant administrator created.');

        return self::SUCCESS;
    }
}
