# LubriStore

LubriStore es una aplicación de comercio para productos y servicios automotrices. El código vigente usa Laravel 13, PHP 8.5, Vue 3, Vite y PrimeVue. Las capacidades y sus límites están descritos en [`docs/README.md`](docs/README.md).

## Requisitos del proyecto

- PHP `^8.5` y Composer, de acuerdo con `composer.json` y `composer.lock`.
- Extensiones PHP para Laravel y las funciones instaladas: entre ellas `curl`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, `zip`, y las extensiones requeridas por Composer. Para desarrollo y pruebas también se usa `pdo_sqlite`.
- MySQL/InnoDB para la instalación compartida de una tienda. La versión concreta de MySQL o MariaDB debe verificarse con la matriz de hosting antes de ofrecer soporte.
- Node.js/npm para compilar frontend. Usa `npm ci`, no `npm install`, para respetar `package-lock.json`.

## Instalación y operación

La guía [`docs/INSTALACION_Y_PREPARACION_COMERCIAL.md`](docs/INSTALACION_Y_PREPARACION_COMERCIAL.md) contiene el procedimiento de instalación, configuración segura, colas, scheduler, actualizaciones, respaldos, recuperación y criterios para un piloto comercial.

No ejecutes `php artisan migrate --seed` como instalación inicial. El `DatabaseSeeder` actual crea usuarios de demostración con credenciales predecibles y productos/stock sintéticos; no es un bootstrap seguro para clientes. Para el primer administrador existe el comando interactivo `php artisan admin:bootstrap-first`; revisa sus condiciones, confirmaciones y límites en el manual antes de ejecutarlo.

## Desarrollo local

1. Instala dependencias PHP con `composer install`.
2. Crea `.env` local desde `.env.example`, configura una base local desechable y genera `APP_KEY` con `php artisan key:generate`.
3. Revisa el destino de base efectivo antes de migrar. En una instalación local vacía autorizada, aplica solo las migraciones necesarias con `php artisan migrate`.
4. Instala frontend con `npm ci` y compila con `npm run build`.
5. Inicia Laravel con `php artisan serve` para desarrollo local.

No copies `.env`, certificados, credenciales, bases ni archivos privados entre instalaciones. Mantén los switches de facturación y comunicaciones externas apagados salvo un procedimiento QA separado y autorizado.

## Estado del producto

El repositorio contiene flujos web, catálogo de servicios, caja/POS, pagos, trabajo de servicios y generación local de algunos documentos. La presencia de código, una prueba local o una aceptación simulada no demuestra que una instalación de cliente esté configurada ni que una emisión haya sido aceptada por SUNAT. LubriStore no es multitenant; el diseño actual corresponde a una instalación por negocio. Consulta la guía de preparación comercial antes de ofrecer una capacidad como disponible.
