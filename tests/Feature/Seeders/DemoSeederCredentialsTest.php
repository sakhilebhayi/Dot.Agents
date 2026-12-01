<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProductionDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Q-04: the repository is public, so the demo seeders hold no password and no third-party domain. */
class DemoSeederCredentialsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_seeders_hold_no_password_or_third_party_address(): void
    {
        foreach ([DatabaseSeeder::class, ProductionDemoSeeder::class] as $seeder) {
            $source = (string) file_get_contents((new \ReflectionClass($seeder))->getFileName());

            $this->assertDoesNotMatchRegularExpression("/Hash::make\\('/", $source, $seeder);
            $this->assertStringNotContainsString('dotagents.com', $source, $seeder);
            $this->assertStringNotContainsString('dotventures.com', $source, $seeder);
        }
    }

    #[Test]
    public function the_demo_seeder_refuses_production_without_the_explicit_flag(): void
    {
        $this->app['env'] = 'production';

        try {
            (new ProductionDemoSeeder)->run();
            $this->fail('ProductionDemoSeeder ran in production without ALLOW_DEMO_SEED.');
        } catch (HttpException $e) {
            $this->assertStringContainsString('ALLOW_DEMO_SEED', $e->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => ProductionDemoSeeder::ADMIN_EMAIL]);
    }

    #[Test]
    public function the_demo_admin_gets_a_fresh_random_password(): void
    {
        $this->seed(ProductionDemoSeeder::class);

        $admin = User::where('email', ProductionDemoSeeder::ADMIN_EMAIL)->firstOrFail();

        $this->assertFalse(Hash::check('DemoAdmin2026!', $admin->password));
        $this->assertDatabaseMissing('users', ['email' => 'demo@dotagents.com']);
    }
}
