<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditEventContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FirstAdminBootstrapCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_interactive_bootstrap_creates_and_audits_the_first_active_admin_without_logging_password(): void
    {
        $password = 'SecureBootstrap#2026';

        $this->artisan('admin:bootstrap-first')
            ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'yes')
            ->expectsQuestion('Nombre del administrador', 'Operador inicial')
            ->expectsQuestion('Correo del administrador', '  OWNER@EXAMPLE.TEST ')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres, mayúsculas, minúsculas, número y símbolo)', $password)
            ->expectsQuestion('Confirma la contraseña', $password)
            ->expectsConfirmation('¿Crear ahora el primer administrador activo para owner@example.test?', 'yes')
            ->expectsOutputToContain('Primer administrador creado y auditado.')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertFalse($admin->can_deliver);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertNotSame($password, $admin->password);
        $this->postJson('/api/v1/auth/login', ['email' => 'OWNER@EXAMPLE.TEST', 'password' => $password])
            ->assertOk()->assertJsonPath('user.role', 'admin');

        $event = AuditLog::query()->where('action', AuditEventContract::USER_CREATED)->firstOrFail();
        $this->assertSame('system', $event->actor_type);
        $this->assertSame((string) $admin->id, $event->auditable_id);
        $this->assertSame(['role' => 'admin', 'is_active' => true], $event->new_values);
        $this->assertStringNotContainsString($password, AuditLog::query()->get()->toJson());
    }

    public function test_bootstrap_refuses_to_run_when_any_admin_already_exists(): void
    {
        User::factory()->create(['role' => 'admin', 'is_active' => false]);

        $this->artisan('admin:bootstrap-first')
            ->expectsOutputToContain('Ya existe una cuenta administradora.')
            ->assertFailed();

        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_production_requires_explicit_option_before_any_prompt_or_write(): void
    {
        config(['app.env' => 'production']);

        $this->artisan('admin:bootstrap-first')
            ->expectsOutputToContain('debes pasar --confirm-production')
            ->assertFailed();

        $this->assertSame(0, User::query()->where('role', 'admin')->count());
    }

    public function test_production_option_still_requires_interactive_destination_confirmation(): void
    {
        config(['app.env' => 'production']);

        $this->artisan('admin:bootstrap-first', ['--confirm-production' => true])
            ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'no')
            ->expectsOutputToContain('No se hicieron cambios.')
            ->assertSuccessful();

        $this->assertSame(0, User::query()->where('role', 'admin')->count());
    }

    public function test_declining_destination_confirmation_makes_no_changes(): void
    {
        $this->artisan('admin:bootstrap-first')
            ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'no')
            ->expectsOutputToContain('No se hicieron cambios.')
            ->assertSuccessful();

        $this->assertSame(0, User::query()->count());
    }

    public function test_invalid_password_or_mismatch_never_creates_an_admin(): void
    {
        $this->artisan('admin:bootstrap-first')
            ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'yes')
            ->expectsQuestion('Nombre del administrador', 'Operador inicial')
            ->expectsQuestion('Correo del administrador', 'owner@example.test')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres, mayúsculas, minúsculas, número y símbolo)', 'weak')
            ->expectsQuestion('Confirma la contraseña', 'different')
            ->expectsOutputToContain('No se creó el administrador.')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditEventContract::USER_CREATED)->count());
    }

    public function test_valid_password_must_be_confirmed_before_creating_an_admin(): void
    {
        $this->artisan('admin:bootstrap-first')
            ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'yes')
            ->expectsQuestion('Nombre del administrador', 'Operador inicial')
            ->expectsQuestion('Correo del administrador', 'owner@example.test')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres, mayúsculas, minúsculas, número y símbolo)', 'SecureBootstrap#2026')
            ->expectsQuestion('Confirma la contraseña', 'SecureBootstrap#2027')
            ->expectsOutputToContain('Las contraseñas no coinciden.')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditEventContract::USER_CREATED)->count());
    }

    public function test_a_contended_bootstrap_lock_refuses_a_second_process(): void
    {
        $database = \DB::connection()->getDatabaseName();
        $name = 'lubristore:first-admin-bootstrap:'.hash('sha256', \DB::connection()->getName().'|'.$database);
        $heldLock = Cache::lock($name, 120);
        $this->assertTrue($heldLock->get());

        try {
            $password = 'SecureBootstrap#2026';
            $this->artisan('admin:bootstrap-first')
                ->expectsConfirmation('¿Confirmas que el entorno y la base mostrados son los correctos?', 'yes')
                ->expectsQuestion('Nombre del administrador', 'Operador inicial')
                ->expectsQuestion('Correo del administrador', 'owner@example.test')
                ->expectsQuestion('Contraseña (mínimo 12 caracteres, mayúsculas, minúsculas, número y símbolo)', $password)
                ->expectsQuestion('Confirma la contraseña', $password)
                ->expectsConfirmation('¿Crear ahora el primer administrador activo para owner@example.test?', 'yes')
                ->expectsOutputToContain('Otro proceso está ejecutando el bootstrap.')
                ->assertFailed();
        } finally {
            $heldLock->release();
        }

        $this->assertSame(0, User::query()->where('role', 'admin')->count());
    }
}
