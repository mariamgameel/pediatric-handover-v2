<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Doctor;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DeploymentReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_does_not_seed_dev_doctors_or_patients_in_production(): void
    {
        $realCsvPath = database_path('seeders/data/patients.csv');
        if (File::exists($realCsvPath)) {
            $this->markTestSkipped('Skipping because a local patients.csv exists.');
        }

        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('db:seed', [
            '--class' => DatabaseSeeder::class,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('doctors', 0);
        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('clinical_updates', 0);
    }

    public function test_dev_data_seeder_does_not_seed_records_in_production_or_staging(): void
    {
        foreach (['production', 'staging'] as $env) {
            $this->app->detectEnvironment(fn () => $env);

            $this->artisan('db:seed', [
                '--class' => DevDataSeeder::class,
                '--force' => true,
            ])->assertExitCode(0);

            $this->assertDatabaseCount('doctors', 0);
            $this->assertDatabaseCount('patients', 0);
            $this->assertDatabaseCount('clinical_updates', 0);
        }
    }

    public function test_root_htaccess_blocks_sensitive_files_and_routes_to_public(): void
    {
        $htaccessPath = base_path('.htaccess');
        $this->assertFileExists($htaccessPath);

        $content = (string) file_get_contents($htaccessPath);

        // Extract all RewriteRule ... [F...] patterns from root .htaccess
        preg_match_all('/^\s*RewriteRule\s+(\S+)\s+-\s+\[[^\]]*F[^\]]*\]/mi', $content, $matches);
        $forbiddenPatterns = $matches[1];
        $this->assertNotEmpty($forbiddenPatterns, 'Root .htaccess must define RewriteRule forbidden patterns.');

        $sensitivePaths = [
            '.env',
            '.env.production',
            '.git/HEAD',
            '.claude/settings.json',
            '.mcp.json',
            'storage/logs/laravel.log',
            'vendor/autoload.php',
            'bootstrap/app.php',
            'database/database.sqlite',
            'composer.json',
            'composer.lock',
            'artisan',
            'AGENTS.md',
            'CLAUDE.md',
            'boost.json',
        ];

        foreach ($sensitivePaths as $path) {
            $blocked = false;
            foreach ($forbiddenPatterns as $pattern) {
                if (preg_match('#' . $pattern . '#i', $path) === 1) {
                    $blocked = true;
                    break;
                }
            }
            $this->assertTrue($blocked, "Root .htaccess did not block direct access to sensitive path: {$path}");
        }

        // Verify Authorization forwarding and rewrite to public/
        $this->assertStringContainsString('HTTP_AUTHORIZATION', $content);
        $this->assertMatchesRegularExpression('/RewriteRule\s+\^\(\.\*\)\$\s+public\/\$1\s+\[L\]/', $content);

        // Also verify application-level route does not expose /.env
        $response = $this->get('/.env');
        $this->assertContains($response->status(), [403, 404]);
        $this->assertStringNotContainsString('APP_KEY=', (string) $response->getContent());
    }

    public function test_public_htaccess_forwards_authorization_and_preserves_cors_options_preflight(): void
    {
        $htaccessPath = public_path('.htaccess');
        $this->assertFileExists($htaccessPath);

        $content = (string) file_get_contents($htaccessPath);

        $this->assertStringContainsString('HTTP_AUTHORIZATION', $content);
        $this->assertStringContainsString('RewriteCond %{REQUEST_METHOD} !OPTIONS', $content);
        $this->assertStringContainsString('Options -MultiViews -Indexes', $content);
    }

    public function test_single_domain_api_entry_point_routes_api_requests_with_script_name_api_php(): void
    {
        $apiEntryPath = base_path('scripts/api.php');
        $this->assertFileExists($apiEntryPath);

        $content = (string) file_get_contents($apiEntryPath);
        $this->assertStringContainsString("/../laravel/storage/framework/maintenance.php'", $content);
        $this->assertStringContainsString("/../laravel/vendor/autoload.php'", $content);
        $this->assertStringContainsString("/../laravel/bootstrap/app.php'", $content);
        $this->assertStringContainsString('REDIRECT_HTTP_AUTHORIZATION', $content);

        // Simulate Apache/LiteSpeed internal rewrite: /api/v1/auth/me -> /api.php
        $unauthRequest = Request::create('/api/v1/auth/me', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/api.php',
            'PHP_SELF' => '/api.php',
            'SCRIPT_FILENAME' => '/home/user/domains/example/public_html/api.php',
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $unauthResponse = $this->app->handle($unauthRequest);
        $this->assertSame(401, $unauthResponse->getStatusCode());
        $unauthPayload = json_decode((string) $unauthResponse->getContent(), true);
        $this->assertFalse($unauthPayload['success'] ?? true);
        $this->assertSame('unauthenticated', $unauthPayload['error']['code'] ?? null);

        // Authenticated request routed through /api.php with Authorization header
        $doctor = Doctor::factory()->create();
        $token = $doctor->createToken('single-domain-test')->plainTextToken;

        $authRequest = Request::create('/api/v1/auth/me', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/api.php',
            'PHP_SELF' => '/api.php',
            'SCRIPT_FILENAME' => '/home/user/domains/example/public_html/api.php',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ]);
        $authResponse = $this->app->handle($authRequest);
        $this->assertSame(200, $authResponse->getStatusCode());
        $authPayload = json_decode((string) $authResponse->getContent(), true);
        $this->assertTrue($authPayload['success'] ?? false);
        $this->assertSame($doctor->doctor_id, $authPayload['data']['doctor']['doctor_id'] ?? null);
    }
}
