<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        abort_if(app()->isProduction(), 500, 'Demo accounts are never seeded in production. Seed the catalogue with AgentPlatformSeeder.');

        // The repository is public: the password is generated here and printed once, never committed.
        $password = Str::password(20);

        User::factory()->withPersonalTeam()->create([
            'name' => 'Platform Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make($password),
        ]);

        $this->command?->line('  <fg=yellow>Local admin:</> admin@example.com / '.$password.'  (shown once)');

        $this->call([
            AgentPlatformSeeder::class,
            EnterpriseSkillsSeeder::class,
            ProductionDemoSeeder::class,
        ]);
    }
}
