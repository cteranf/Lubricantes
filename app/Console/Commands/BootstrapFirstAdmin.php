<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditService;
use App\Support\AuditEventContract;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Throwable;

class BootstrapFirstAdmin extends Command
{
    protected $signature = 'admin:bootstrap-first {--confirm-production : Permite continuar interactivamente cuando APP_ENV=production}';

    protected $description = 'Crea el primer administrador de la instalación una sola vez, mediante consola interactiva.';

    public function handle(AuditService $audit): int
    {
        $environment = (string) config('app.env');
        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        $serverVersion = null;

        if ($connection->getDriverName() === 'mysql') {
            try {
                $databaseState = $connection->selectOne('SELECT DATABASE() AS database_name, VERSION() AS server_version');
            } catch (Throwable) {
                $this->error('No se pudo verificar la base MySQL efectiva. No se hicieron cambios.');

                return self::FAILURE;
            }

            if (! is_string($databaseState?->database_name) || $databaseState->database_name !== $database) {
                $this->error('La base MySQL efectiva no coincide con la configuración de la conexión. No se hicieron cambios.');

                return self::FAILURE;
            }

            $serverVersion = is_string($databaseState->server_version) ? $databaseState->server_version : null;
        }

        if ($environment === 'production' && ! $this->option('confirm-production')) {
            $this->error('En production debes pasar --confirm-production y confirmar nuevamente el destino en la consola.');

            return self::FAILURE;
        }

        if (User::query()->where('role', 'admin')->exists()) {
            $this->error('Ya existe una cuenta administradora. Este comando no crea ni recupera administradores existentes.');

            return self::FAILURE;
        }

        $cacheDriver = (string) config('cache.default');
        $store = Cache::store()->getStore();
        if (($cacheDriver === 'array' && ! app()->environment('testing')) || ! $store instanceof LockProvider) {
            $this->error('La caché configurada no ofrece un lock compartido seguro para el bootstrap. Configura un store con locks atómicos y vuelve a verificarlo.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Entorno efectivo: '.$environment);
        $this->line('Conexión efectiva: '.$connection->getName().' ('.$connection->getDriverName().')');
        $this->line('Base efectiva: '.$database);
        if ($serverVersion !== null) {
            $this->line('Versión del servidor: '.$serverVersion);
        }
        $this->warn('El comando solo crea el primer administrador. No modifica usuarios ni datos de negocio existentes.');

        if (! $this->confirm('¿Confirmas que el entorno y la base mostrados son los correctos?', false)) {
            $this->comment('No se hicieron cambios.');

            return self::SUCCESS;
        }

        $name = trim((string) $this->ask('Nombre del administrador'));
        $email = mb_strtolower(trim((string) $this->ask('Correo del administrador')));
        $password = (string) $this->secret('Contraseña (mínimo 12 caracteres, mayúsculas, minúsculas, número y símbolo)', false);
        $passwordConfirmation = (string) $this->secret('Confirma la contraseña', false);

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        if ($validator->fails()) {
            $this->error('No se creó el administrador. Revisa los datos ingresados:');
            foreach ($validator->errors()->all() as $message) {
                $this->line('- '.$message);
            }

            return self::FAILURE;
        }

        if (! hash_equals($password, $passwordConfirmation)) {
            $this->error('Las contraseñas no coinciden. No se hicieron cambios.');

            return self::FAILURE;
        }

        if (! $this->confirm('¿Crear ahora el primer administrador activo para '.$email.'?', false)) {
            $this->comment('No se hicieron cambios.');

            return self::SUCCESS;
        }

        $lockName = 'lubristore:first-admin-bootstrap:'.hash('sha256', DB::connection()->getName().'|'.$database);
        try {
            $lock = Cache::lock($lockName, 120);
            $lockAcquired = $lock->get();
        } catch (Throwable) {
            $this->error('No se pudo adquirir el lock de bootstrap. No se hicieron cambios. Revisa el store de caché y su conexión.');

            return self::FAILURE;
        }

        if (! $lockAcquired) {
            $this->error('Otro proceso está ejecutando el bootstrap. No se hicieron cambios.');

            return self::FAILURE;
        }

        try {
            $created = DB::transaction(function () use ($audit, $name, $email, $password): ?User {
                if (User::query()->where('role', 'admin')->exists()) {
                    return null;
                }

                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => Hash::make($password),
                    'role' => 'admin',
                    'can_deliver' => false,
                    'is_active' => true,
                ]);

                $audit->recordSystem(
                    AuditEventContract::USER_CREATED,
                    AuditEventContract::RESULT_SUCCEEDED,
                    auditableType: 'user',
                    auditableId: (string) $user->id,
                    newValues: ['role' => $user->role, 'is_active' => $user->is_active]
                );

                return $user;
            });
        } finally {
            $lock->release();
        }

        if ($created === null) {
            $this->error('Ya existe una cuenta administradora. No se hicieron cambios.');

            return self::FAILURE;
        }

        $this->info('Primer administrador creado y auditado. La contraseña no se mostró ni se registró.');

        return self::SUCCESS;
    }
}
