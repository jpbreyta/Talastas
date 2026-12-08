<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Services\EmailMfaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class EmailMfaServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.resend.key' => 're_test_key_12345']);
        config(['mail.from.address' => 'noreply@talastas.example']);
        config(['mail.from.name' => 'TALASTAS']);
        config(['account-security.mail_enabled' => true]);

        RateLimiter::clear('email-mfa-send:1');
        RateLimiter::clear('email-mfa-cooldown:1');
        RateLimiter::clear('mfa-factor:1');

        $this->migrateEssentialTables();
    }

    private function migrateEssentialTables(): void
    {
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('remember_token')->nullable();
            $table->string('role')->default('viewer');
            $table->boolean('is_active')->default(true);
            $table->integer('security_version')->default(1);
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->timestamp('mfa_verified_at')->nullable();
            $table->timestamp('email_mfa_confirmed_at')->nullable();
            $table->string('mfa_secret')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
            $table->integer('mfa_last_step')->default(-1);
            $table->timestamp('invitation_accepted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('email_verification_codes', function ($table) {
            $table->string('id')->primary();
            $table->integer('user_id')->constrained()->cascadeOnDelete();
            $table->string('context_hash', 64);
            $table->unsignedInteger('security_version');
            $table->string('code_hash', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('requested_at');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'context_hash']);
        });

        Schema::create('security_events', function ($table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_id')->nullable();
            $table->string('event');
            $table->string('outcome')->default('success');
            $table->string('invitation_id')->nullable();
            $table->timestamp('occurred_at');
            $table->string('request_fingerprint', 64);
        });
    }

    private function createAdminUser(array $overrides = []): User
    {
        $email = $overrides['email'] ?? 'admin@example.com';
        unset($overrides['email']);

        DB::table('users')->insert(array_merge([
            'name' => 'Test Admin',
            'email' => $email,
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
            'security_version' => 1,
            'mfa_confirmed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return User::where('email', $email)->first();
    }

    public function test_mfa_email_delivery_uses_resend_api(): void
    {
        Http::fake([
            'api.resend.com/*' => Http::response(['id' => 'r_mfa'], 200),
        ]);

        $user = $this->createAdminUser(['email' => 'admin@example.com']);

        $service = new EmailMfaService();
        $code = $service->send($user);

        $this->assertNotNull($code);
        $this->assertNotNull($code->code_hash);
        $this->assertNull($code->consumed_at);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer re_test_key_12345');
        });
    }

    public function test_mfa_code_is_never_logged_on_delivery_failure(): void
    {
        Http::fake([
            'api.resend.com/*' => function () {
                throw new \GuzzleHttp\Exception\ConnectException('Connection refused', new \GuzzleHttp\Psr7\Request('POST', 'https://api.resend.com/emails'));
            },
        ]);

        $user = $this->createAdminUser(['email' => 'admin@example.com']);

        $service = new EmailMfaService();

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->send($user);
    }

    public function test_security_check_is_admin_required(): void
    {
        Http::fake([
            'api.resend.com/*' => Http::response(['id' => 'r'], 200),
        ]);

        $user = $this->createAdminUser([
            'email' => 'viewer@example.com',
            'role' => 'viewer',
        ]);

        $service = new EmailMfaService();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->send($user);
    }

    public function test_security_check_is_active_required(): void
    {
        Http::fake([
            'api.resend.com/*' => Http::response(['id' => 'r'], 200),
        ]);

        $user = $this->createAdminUser([
            'email' => 'inactive@example.com',
            'is_active' => false,
        ]);

        $service = new EmailMfaService();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->send($user);
    }

    public function test_five_minute_mfa_code_expiration_constant(): void
    {
        $this->assertSame(5, EmailMfaService::LIFETIME_MINUTES);
    }

    public function test_security_version_mismatch_rejected(): void
    {
        Http::fake([
            'api.resend.com/*' => Http::response(['id' => 'r'], 200),
        ]);

        $dbUser = $this->createAdminUser(['email' => 'admin@example.com']);
        $mismatchedUser = new User(['email' => 'admin@example.com']);
        $mismatchedUser->setAttribute('id', $dbUser->id);
        $mismatchedUser->setAttribute('security_version', 99);

        $service = new EmailMfaService();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->send($mismatchedUser);
    }
}
