<?php

namespace App\Support;

use RuntimeException;

final class HostingerLocalOnlyQaSeederGuard
{
    public const AUTHORIZED_DATABASE = 'u387317232_qa_lubricantes';

    /** @throws RuntimeException */
    public function assertEnvironment(string $environment, bool $localOnly): void
    {
        if ($environment !== 'staging') {
            throw new RuntimeException('Seeder QA rechazado: APP_ENV debe ser exactamente staging.');
        }

        if (! $localOnly) {
            throw new RuntimeException('Seeder QA rechazado: ELECTRONIC_INVOICING_LOCAL_ONLY debe estar activo.');
        }
    }

    /** @throws RuntimeException */
    public function assertDatabase(string $driver, ?string $database, ?string $engine): void
    {
        if ($driver !== 'mysql') {
            throw new RuntimeException('Seeder QA rechazado: se requiere la conexión MySQL efectiva de Hostinger QA.');
        }

        if ($database !== self::AUTHORIZED_DATABASE) {
            throw new RuntimeException('Seeder QA rechazado: la base efectiva no coincide exactamente con la base QA autorizada.');
        }

        if (strtolower((string) $engine) !== 'innodb') {
            throw new RuntimeException('Seeder QA rechazado: el motor efectivo debe ser InnoDB.');
        }
    }
}
