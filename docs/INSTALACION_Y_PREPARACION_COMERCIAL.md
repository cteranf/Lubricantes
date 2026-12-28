# Instalación y preparación comercial de LubriStore

## Propósito y alcance

Esta guía organiza una instalación reproducible y los pasos para evaluar un piloto con un lubricentro. No es una autorización para desplegar, migrar una base real, habilitar pagos o emitir comprobantes. Cada ejecución requiere un destino identificado, un release aprobado y autorización operativa propia.

El repositorio revisado para esta guía está en `main` en el commit `1e5c28c3d0d68ec493452f3035bed97724416bb8`. Esto identifica el árbol local usado para redactar la guía; **no identifica el SHA desplegado en ningún servidor**. Antes de instalar o actualizar, comprobar el SHA del artefacto objetivo y del servidor por separado.

El sistema actual no es multitenant. El modelo comercial y técnico que puede evaluarse es una instalación aislada por lubricentro, con base, archivos, configuración, cuentas y respaldos propios. No alojar varios negocios en la misma base creyendo que existe aislamiento por tenant.

## Lo que hay que decidir antes de ofrecer el sistema

Antes de cotizar un piloto, el propietario debe decidir y documentar:

- Qué se vende: licencia/uso del software, instalación y mantenimiento, servicio administrado, o una combinación.
- Precio inicial y recurrente, qué incluye cada nivel, duración y forma de renovación.
- Quién contrata y paga hosting, dominio, correo y pasarela; quién conserva la propiedad de cuentas y datos.
- Alcance de instalación, capacitación, soporte, horario de atención, tiempos de respuesta y canal de escalamiento.
- Política de respaldo, retención, restauración, actualizaciones y salida del cliente/exportación de sus datos.
- Qué métodos de pago, despacho/recojo, comprobantes y servicios se incluirán en el piloto. Lo no probado debe aparecer como pendiente, no como incluido.
- Términos comerciales, privacidad, tratamiento de datos, responsabilidades tributarias y documentos que requieran revisión profesional.

Estas decisiones no se resuelven solo con código. Esta guía no propone precios ni reemplaza revisión contable, tributaria, contractual o de privacidad.

## Requisitos técnicos

La plataforma declarada por Composer es PHP `^8.5` y Laravel `^13.0`. El frontend usa Vue 3, Vite y PrimeVue. Requisitos comprobados en el proyecto:

- PHP 8.5 compatible con Composer y las extensiones exigidas por `composer.lock`. El corte de actualización comprobó `curl`, `fileinfo`, `mbstring`, `exif`, `gd`, `intl`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `soap`, `xsl` y `zip`; vuelve a ejecutar los controles en la versión exacta del artefacto y del hosting.
- Composer, `composer.lock`, Node/npm y `package-lock.json`. Node se necesita para compilar frontend o para el pipeline de build; el hosting puede recibir el artefacto ya compilado.
- MySQL con InnoDB para operaciones transaccionales y concurrencia. MySQL 8.4.3/InnoDB se ha usado en pruebas aisladas documentadas. No se debe prometer compatibilidad de otra versión o MariaDB sin ejecutar las migraciones y pruebas pertinentes allí.
- HTTPS, cron/scheduler cuando se habiliten tareas, procesos de cola supervisados cuando existan trabajos que deban procesarse, almacenamiento privado persistente y espacio para respaldos.

Confirma que CLI, PHP web, workers y cron usan PHP 8.5. `php -v` solo confirma el CLI. Contrasta extensiones y plataforma con:

```sh
php -v
php -m
composer check-platform-reqs
```

Los comandos deben ejecutarse con el PHP y directorio del release objetivo. No cambiar globalmente el PHP de otros proyectos para instalar LubriStore.

## Instalación nueva en entorno local o QA aislado

### Preparación

1. Seleccionar un commit/tag inmutable revisado. No instalar una rama de trabajo ni mezclar archivos locales sin revisión.
2. Crear una base y un usuario propios para la instalación. Para QA, usar una base desechable dedicada. Antes de migrar o escribir, iniciar Laravel con esa configuración y comprobar por la conexión efectiva `SELECT DATABASE()`, versión del servidor y motor de las tablas implicadas. No basta con leer `.env`.
3. Crear un directorio privado de almacenamiento persistente separado del webroot. En producción, no poner XML, ZIP, PDF fiscal, certificados o adjuntos privados bajo `public/`.
4. Mantener QA y producción separados por servidor/base, almacenamiento, correo, pagos y variables. No clonar secretos de producción a QA.

### Instalación desde el release

En una carpeta de release vacía y usando los lockfiles versionados:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci
npm run build
```

Si Node no está disponible en el host, ejecutar el build en un pipeline con el mismo `package-lock.json` y publicar `public/build` del artefacto objetivo. No reutilizar assets de otra rama o release.

Crear el `.env` localmente desde `.env.example`; no versionarlo, copiarlo a artefactos ni pegar secretos en tickets/logs. Como mínimo, configurar para el entorno específico:

- `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL` y `APP_TIMEZONE`.
- Conexión propia de base MySQL/InnoDB y credenciales de menor privilegio necesarias para la aplicación.
- Driver de sesión, cache, filesystem, cola y mail adecuados a la instalación.
- Configuración de pasarela únicamente si el piloto la incluye y después de completar sandbox/webhooks y autorización correspondiente.
- Variables privadas de contacto u otros servicios solo si esa función se venderá y opera.

Después de revisar destino y configuración:

```sh
php artisan key:generate
php artisan migrate:status --no-ansi
php artisan migrate
```

`key:generate` corresponde a una instalación nueva y debe ocurrir una sola vez. En servidores ya instalados conserva su `APP_KEY`; cambiarla invalida datos cifrados/sesiones. En producción, usar la variante de migración aprobada para el despliegue y no el comando de desarrollo sin revisar antes el destino.
El build se hace una vez por artefacto en el paso anterior; no hace falta repetirlo después de migrar si los fuentes y dependencias frontend no cambiaron.

**No ejecutes `php artisan migrate --seed`**. El `DatabaseSeeder` vigente crea cuentas de demostración con contraseñas predecibles y catálogo/inventario aleatorios. Sus datos no son datos de un cliente. Para el primer administrador, el proyecto dispone ahora del comando interactivo `admin:bootstrap-first`, descrito más abajo; no se crean credenciales predeterminadas ni se habilita un endpoint público de bootstrap.

El comando `storage:link` solo se usa si una instalación necesita el disco público de imágenes (`storage/app/public`). No enlaza ni expone `storage/app/private`.

### Variables fiscales y de QA

Valores seguros de referencia; no copiar como configuración universal:

```dotenv
ELECTRONIC_INVOICING_ENABLED=false
ELECTRONIC_INVOICING_LOCAL_ONLY=false
SUNAT_BETA_RECEIPT_SUMMARY_ENABLED=false
ELECTRONIC_INVOICING_QA_EMAIL_ENABLED=false
ELECTRONIC_INVOICING_QA_EMAIL_RECIPIENTS=
```

Local-only es una guarda para recorridos locales permitidos en QA `staging`; no habilita producción ni transporte. Beta permanece apagado y el correo QA es solo staging/local-only, opt-in, con lista vacía por defecto. No copies certificados sintéticos ni el perfil `synthetic_qa` a una instalación real. Revisa [`Generación local-only en QA`](FACTURACION_ELECTRONICA_QA_LOCAL_ONLY.md), [`Perfil tributario sintético`](QA_PERFIL_TRIBUTARIO_SYNTHETIC.md) y [`Correo QA`](FACTURACION_CORREO_QA.md) antes de cualquier prueba. Ninguna firma/XSD, resultado LOCAL-SIM, correo QA o prueba interceptada acredita aceptación SUNAT.

## Alta segura del primer administrador

El comando `php artisan admin:bootstrap-first` es una operación manual de consola. Debe ejecutarse desde la raíz del release, con la configuración efectiva ya revisada y una caché que proporcione locks atómicos. En `production` requiere además el flag deliberado `--confirm-production`. Ejemplos de invocación (no contienen usuario ni contraseña):

```sh
php artisan admin:bootstrap-first
php artisan admin:bootstrap-first --confirm-production
```

El segundo comando solo corresponde a una instalación de producción nueva, después de verificar la base y tener una ventana autorizada. El comando muestra entorno, conexión y nombre de base; exige confirmar ese destino, solicita nombre/correo y lee dos veces la contraseña sin eco. La contraseña debe tener al menos 12 caracteres con mayúsculas, minúsculas, número y símbolo. No admite credenciales por argumentos, variables de entorno, archivo ni salida de consola.

Solo crea un usuario si no existe **ningún** usuario con rol `admin`, incluso inactivo. Repite esa comprobación bajo un lock y dentro de la transacción; si otro proceso ganó, aborta. Se crea activo, `can_deliver=false`, con hash de contraseña y evento de auditoría con actor del sistema. El comando no cambia permisos de otros usuarios, no crea datos de tienda y no envía correos. La capa de lock debe ser compartida por cualquier proceso que pueda ejecutar bootstrap; no usar un cache `array` fuera de `testing`.

Después, inicia sesión por HTTPS y comprueba que la cuenta funciona. Luego usa la administración normal de Usuarios para crear cuentas con roles mínimos (por ejemplo, Facturación, Tesorería o cajero/asignaciones según el alcance). Si ya existe cualquier admin, no se usa este comando para recuperar acceso: seguir el flujo administrativo autorizado de restablecimiento o el procedimiento de recuperación aprobado.

No ejecutar el comando en Hostinger o en una base existente por esta guía. La ejecución solo ocurre como parte de una instalación nueva expresamente autorizada y tras confirmar el destino mostrado.

### Evidencia de ensayo local

El 2026-12-26 se hizo un ensayo de instalación con esquema nuevo en Laragon sobre la base desechable `lubristore_first_admin_bootstrap_20261215_test`. Laravel confirmó antes de migrar `APP_ENV=testing`, MySQL 8.4.3 y, después de aplicar migraciones, 93 tablas InnoDB y 106 filas de migración. El comando creó y auditó un primer administrador sintético. Una segunda ejecución fue rechazada porque ya existía una cuenta `admin`; no se creó otra. La contraseña no se mostró ni quedó en la salida.

Se generó un dump de esa base sintética y se restauró en el esquema QA `lubristore_install_restore_20261226_test`, creado solo después de que Laravel verificó que no existía. Laravel confirmó en el destino restaurado MySQL 8.4.3, 93 tablas (todas InnoDB), 106 filas de migración, un usuario administrador y un evento `user.created`. El archivo SQL temporal se retiró después de comprobar la restauración; ambas bases quedan como evidencia local.

También se preparó una copia limpia del árbol local en un directorio temporal, excluyendo `.env`, almacenamiento privado existente, `.git`, `vendor`, `node_modules` y assets compilados. En esa copia se ejecutaron `composer install`, `npm ci` y `npm run build`; luego Composer se volvió a instalar con `--no-dev --optimize-autoloader` y `composer check-platform-reqs --no-dev` pasó. Vite emitió su aviso habitual de un chunk superior a 500 kB. La copia se configuró con un `.env` generado solo allí y una `APP_KEY` temporal, sin copiar valores del `.env` del checkout.

Laravel verificó, antes de crear `lubristore_clean_release_20261226_test`, el servidor local `127.0.0.1:3306`, MySQL 8.4.3, `information_schema` como conexión de preflight y que el esquema objetivo no existía. Tras crearlo desde esa conexión de Laravel, la misma aplicación confirmó el nombre efectivo, InnoDB por defecto y cero tablas antes de migrar. Las migraciones terminaron; se observaron 93 tablas, todas InnoDB. `admin:bootstrap-first` creó y auditó un administrador exclusivamente sintético. Un segundo intento en esa instalación fue rechazado (`Ya existe una cuenta administradora`) y no creó otro administrador. Luego se accedió por navegador a `http://127.0.0.1:8026/login`, la sesión autenticada mostró la cuenta de administrador y se cerró desde la interfaz. El navegador ofreció guardar la clave; se eligió no guardarla. El servidor temporal se detuvo tras identificar su proceso y comprobar que el puerto quedó sin listener.

Para probar la parte de archivos sin copiar datos privados, se creó un único marcador sintético en `storage/app/private` de la copia temporal, se comprimió, se extrajo en otro directorio temporal y se comparó su SHA-256; coincidió. No había documentos privados reales en la copia ni se simuló la restauración de adjuntos fiscales. El ensayo previo ya cubrió dump/restauración de base. Juntos demuestran restauración de esquema y recorrido técnico de archivo sintético, pero no una recuperación coordinada de archivos reales de cliente.

En la misma ejecución, PHP CLI fue 8.5.13, Composer 2.11.1, Node 24.22.0 y npm 11.19.1. `composer validate --no-check-publish` pasó con una advertencia de restricción exacta en `barryvdh/laravel-dompdf`; `composer check-platform-reqs` pasó. `FirstAdminBootstrapCommandTest` pasó con 8 pruebas y 61 assertions usando SQLite `:memory:` según `phpunit.xml`; el ensayo manual añadió la comprobación HTTP de login contra la base MySQL nueva. La copia limpia procede del árbol local de trabajo y no de un tag o artefacto inmutable firmado; no se probó la instalación desde un release publicado.

Como seguimiento, el 2026-12-26 se generó un archivo fuente con `git archive` desde el commit local `ad9cd69f901356688c69c72ecaf560ef774a3149`. El archivo tuvo 1,208 archivos y SHA-256 `1B7ACD19FBF053FAA54F68FE4858752FC3993AD30E5CC8DE049FABE50956F2F4`; no contenía `.env`. En una extracción aislada se instalaron dependencias desde `composer.lock` (`composer install --no-dev --optimize-autoloader`), pasó `composer check-platform-reqs --no-dev`, se instalaron dependencias desde `package-lock.json` (`npm ci`) y `npm run build` terminó. Vite avisó que el chunk principal supera 500 kB y que `caniuse-lite` está desactualizado; no se modificó la configuración para ocultar esos avisos.

Laravel confirmó primero la conexión local `127.0.0.1:3306`, MySQL 8.4.3 e `information_schema` como destino de preflight. La base desechable nueva `lubristore_release_artifact_ad9cd69_20261226_test` no existía; se creó únicamente después de comprobarlo. Antes de migrar, Laravel verificó que esa era la base efectiva, InnoDB como motor predeterminado y cero tablas. `php artisan migrate --force` terminó desde la extracción del archivo; después se comprobaron 93 tablas, todas InnoDB, y 106 filas de migración. Una segunda ejecución respondió `Nothing to migrate`. El commit no incorpora ni modifica archivos de migración. `admin:bootstrap-first --help` se registró desde esta copia. Desde la extracción del ZIP final, una instancia temporal escuchó en `127.0.0.1:8031`; `GET /login` respondió HTTP 200. Se cerró el proceso iniciado y se confirmó que el puerto quedó sin listener. No se creó un administrador ni se hizo autenticación HTTP en esta última verificación; esas acciones tienen evidencia separada del ensayo anterior.

Se armó además un candidato ZIP de distribución con el código del archivo fuente y los 68 archivos de `public/build`. Tiene 1,273 archivos y SHA-256 `BB90DB3A5B25486524F65542752AA58B3D092AF090C4924A527CC4E97A23236`; el `manifest.json` tiene SHA-256 `EE09C68BF2D27DC63B83ABD13BC27CEDE650F5C2C6A51F242D2FAA82D78098AC`. Se excluyeron del paquete tres scripts `storage/framework/qa_*` que venían en el archivo fuente, además de `.env` real, `vendor`, `node_modules`, llaves/certificados y logs. Al extraer el ZIP, los 1,273 hashes coincidieron con el directorio de preparación y los 67 archivos referenciados por el manifest existían. Desde esa extracción se repitió `composer install --no-dev --optimize-autoloader`, pasó `composer check-platform-reqs --no-dev` y `php artisan migrate:status` mostró las 106 migraciones como `Ran` en la QA local. Con dependencias de desarrollo instaladas solo en la extracción, `FirstAdminBootstrapCommandTest` pasó con 8 pruebas y 61 assertions en PHP 8.5.13. Una instancia local del paquete respondió `GET /login` con HTTP 200 y fue detenida; no se autenticó en esa instancia. El ZIP es un candidato local verificado, no un artefacto firmado ni publicado. Tampoco prueba actualización desde una base existente ni recuperación coordinada de adjuntos privados reales.

En la revisión local posterior, el candidato se sirvió desde `http://127.0.0.1:8032` con la base desechable anterior y los switches fiscales apagados en el proceso temporal. El navegador cargó `/services`, mostró la navegación pública y el estado vacío de 0 servicios; no se insertaron fixtures de catálogo. La estructura accesible incluyó búsqueda y regiones de resultados/paginación. No se pudo autenticar en pantallas administrativas ni controlar y verificar los viewports solicitados de 1280×900 y 390×844; por ello esta comprobación no cierra QA visual responsive ni Facturación/órdenes de trabajo.

Para avanzar con la autenticación, como MySQL local no escuchaba en `127.0.0.1:3306`, se preparó una SQLite nueva y aislada en `storage/framework/testing` con `APP_ENV=testing`, sesiones de archivo y switches fiscales apagados. Laravel confirmó el archivo efectivo y las migraciones terminaron. El comando protegido `admin:bootstrap-first` creó y auditó un administrador sintético; su contraseña no se mostró. Se intentó servirlo en `127.0.0.1:8032` y de nuevo con `php artisan serve` en `127.0.0.1:8033`; Chrome informó `ERR_CONNECTION_TIMED_OUT` y la solicitud local tampoco recibió HTTP. No se completó autenticación ni revisión administrativa. Se detuvieron los procesos iniciados y se retiraron la SQLite, la cuenta sintética y los logs temporales; no quedaron credenciales ni datos de esas cuentas.

`.env` del checkout no se modificó. La evidencia sigue siendo local y sintética: no demuestra compatibilidad con otra versión de MySQL/MariaDB, una actualización de instalación existente, ni configuración o despliegue en hosting.

## Configuración de usuarios y negocio

Completa el alta en este orden y con datos autorizados para esa instalación. No copies el perfil tributario, el RUC, los certificados ni datos de contacto del emisor de otra instalación.

1. **Primer acceso administrativo.** Solo en una instalación nueva, crea la primera cuenta con `php artisan admin:bootstrap-first` siguiendo la sección anterior. No uses `migrate --seed`, credenciales compartidas ni el registro público para crear un administrador. Inicia sesión con esa cuenta y confirma el dominio de la instalación.
2. **Datos del negocio.** En `Administración → Datos del negocio` (`/admin/business-profile`), registra los nombres comerciales/legales y contactos autorizados, la dirección fiscal y el logo si corresponde. El formulario admite RUC peruano y valida su estructura/dígito de control localmente; esa comprobación no consulta SUNAT ni certifica titularidad. Las opciones de boleta/factura indican qué puede solicitar el comprador; no emiten comprobantes. La disponibilidad comercial del módulo y la configuración técnica de emisión se controlan aparte en Facturación electrónica.
3. **Perfil tributario.** Regístralo solo cuando el negocio haya confirmado sus datos y el régimen con su responsable contable. La versión administrativa tiene vigencia e historial; `pending_review` significa que la elegibilidad no está revisada, no aprobación. Si no hay datos confirmados, conserva el perfil sin configurar: no asignes RUS/RER/RMT/General por defecto. Un perfil no habilita emisión, no completa tasas y no reinterpreta ventas históricas. No uses `synthetic_qa` en una instalación comercial.
4. **Operación física y catálogo.** En `Inventario y logística → Sedes` y `Almacenes`, crea la estructura real y relaciónala correctamente antes de vender. Luego carga categorías, marcas y productos; configura los precios y disponibilidad inicial por los flujos de recepción/inventario existentes. Los servicios se registran en su catálogo independiente y no llevan stock. No escribas directamente `products.stock` ni inventes existencias para cerrar el alta.
5. **Pagos y entrega.** Configura solo los métodos de pago y modalidades que el negocio realmente podrá atender, y revisa sedes, almacenes, tarifas y recepción. No marques un voucher como pago aprobado. Las cuentas de recepción y aprobación de transferencias pertenecen a Tesorería según sus permisos; el rol de administrador no concede esa facultad automáticamente.
6. **Cuentas del personal.** En `Administración → Usuarios` (`/admin/users`), crea una cuenta individual y activa con el rol mínimo necesario. El backend admite `admin`, `customer`, `treasury`, `billing` y `service_technician`; evita cuentas compartidas. `admin` no implica Tesorería, Facturación, cajero POS ni técnico. Un cajero además requiere asignación explícita a caja/sede; un técnico necesita rol y asignación activa por sede. No concedas `can_deliver` como sustituto de esos permisos.
7. **Comprobación de salida.** Revisa contactos, dominio, cuentas activas, sedes/almacenes y configuración de pago/entrega con datos sintéticos aislados antes del piloto. Comprueba las colas necesarias según la sección siguiente. Mantén apagados los switches fiscales y de correo QA salvo una ventana de pruebas autorizada.

### Registro de clientes

El comprador puede crear su propia cuenta desde `/register`, que usa `POST /api/v1/auth/register`. El backend crea únicamente un usuario `customer`, normaliza el correo y envía el proceso de verificación; el cliente debe verificarlo antes de iniciar sesión. El formulario público no crea roles administrativos. El alta de cuentas de personal se realiza desde `/admin/users` con sesión administrativa activa. Si el correo de verificación no está operativamente configurado, no prometas que el cliente recibirá el enlace ni omitas el requisito de verificación; prepara primero el servicio de correo para el entorno y valida su funcionamiento en QA.

Los datos de compradores pertenecen a esa instalación. No reutilices datos de otra cuenta, no asignes al cliente una cuenta por coincidencia de RUC/correo y no uses un registro público para probar permisos de personal.

### Verificación automatizada del alta — 2026-12-27

Se ejecutaron `FirstAdminBootstrapCommandTest`, `UserAdministrationTest`, `AdminUsersFrontendTest`, `BusinessProfileTest` y `BusinessProfileFrontendTest`: **36 pruebas y 315 assertions aprobadas** en PHP 8.5.13 con SQLite `:memory:`. Cubren el bootstrap protegido del primer administrador, el registro público limitado a `customer` con verificación de correo, administración de usuarios y permisos, y lectura/actualización del perfil del negocio. Se usó configuración de prueba explícita con correo `log`, sin Hostinger ni transporte externo. El bootstrap indicado por el `phpunit.xml` no pudo abrirse desde este runtime; las clases se corrieron con `--no-configuration` y variables de proceso aisladas. No se editó el XML ni se debilitaron las guardas. Esto valida los contratos automatizados, no la entrega real del correo ni la revisión visual en el hosting.

## Colas y tareas programadas

La configuración incluye colas Laravel de database, verificación de correo, procesamiento de imágenes y facturación. La aplicación registra cada minuto `inventory:expire-reservations` y `electronic-invoices:recover-processing` en `app/Console/Kernel.php`. El scheduler no reemplaza un worker.

1. Inventariar cada job y su conexión/cola efectiva en el release y en la configuración cacheada.
2. Instalar cron/scheduler `php artisan schedule:run` cada minuto únicamente tras confirmar entorno, base y configuración.
3. Supervisar workers por cola necesaria, con límites revisados y logs restringidos. No usar un worker general que consuma colas no aprobadas.
4. Separar correo de verificación (`email_verification` / `email-verification`) e imágenes (`image_processing` / `image-processing`) cuando se habiliten.
5. No iniciar workers `electronic-invoices` ni trabajos Beta como parte rutinaria de una venta. Esta guía no habilita emisión fiscal. No instalar en producción el worker `billing-qa-email`; es una herramienta de prueba staging con SMTP/allowlist específicos.
6. Antes de cambiar switches o configuración de cola, detener de forma controlada únicamente workers identificados, refrescar config y verificar su nueva configuración antes de reanudarlos.

Los valores de `QUEUE_CONNECTION=sync` en `.env.example` no bastan para dar por operativo el procesamiento durable. Debe confirmarse qué colas necesita el release y quién las supervisará.

Con la conexión/configuración ya verificada, los comandos de referencia para workers separados son:

```sh
php artisan queue:work email_verification --queue=email-verification --sleep=3 --tries=3 --timeout=120
php artisan queue:work image_processing --queue=image-processing --sleep=3 --tries=3 --timeout=120
```

Ejecutar solo los workers que el piloto realmente requiere y mantenerlos bajo un supervisor del sistema. Si el release asigna trabajos a la conexión/cola general database, configurarla y supervisarla explícitamente; no usar un worker general para “ver qué hay”. Para cron Unix, la línea usual del scheduler, después de inspeccionar tareas y destino, es:

```cron
* * * * * cd /ruta/al/release && php artisan schedule:run >> /dev/null 2>&1
```

En Windows/Laragon, configurar una tarea programada equivalente bajo la cuenta que tiene acceso al release y al PHP correcto. No usar cron del sistema para QA fiscal o correo sin confirmar la política, base y switches efectivos.

## Valores de seguridad para producción

Estos son valores de control y no contienen secretos. No habilitan ninguna función por sí mismos:

```dotenv
APP_ENV=production
APP_DEBUG=false
ELECTRONIC_INVOICING_ENABLED=false
ELECTRONIC_INVOICING_LOCAL_ONLY=false
SUNAT_BETA_RECEIPT_SUMMARY_ENABLED=false
ELECTRONIC_INVOICING_QA_EMAIL_ENABLED=false
ELECTRONIC_INVOICING_QA_EMAIL_RECIPIENTS=
PAYMENT_MOCK_ENABLED=false
MERCADOPAGO_SANDBOX=true
```

`MERCADOPAGO_SANDBOX=true` conserva pagos fuera de un modo real mientras se valida el despliegue; cambiarlo y cargar credenciales de producción es una decisión separada que exige pruebas de integración, webhooks y autorización. No incluir credenciales en esta guía, en Git ni en capturas.

## Actualización de una instalación

1. Registrar dominio/instalación, SHA real en ejecución, rama/tag, estado Git/artefacto, PHP web/CLI/worker, `migrate:status`, switches efectivos, colas y almacenamiento. Si el servidor no conserva `.git`, comprobar el manifiesto del artefacto.
2. Comparar migraciones desde el SHA instalado hasta el release objetivo y revisar cambios de migraciones existentes. Una migración ya ejecutada no vuelve a ejecutarse por editar su archivo.
3. Ensayar la actualización y restore en una copia aislada de base y `storage/app/private` usando la misma versión del servidor. No probar rollback destructivo sobre producción.
4. Tomar backup consistente de base y archivos privados antes de la ventana. Verificar que el respaldo se puede abrir/restaurar en un entorno aislado.
5. Publicar el release inmutable, instalar Composer con lockfile, publicar assets correctos, revisar `migrate:status` y aplicar únicamente migraciones aprobadas.
6. Limpiar/reconstruir caches tras verificar las variables efectivas:

   ```sh
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

7. Validar health checks, autenticación y vistas autorizadas, logs y permisos de almacenamiento. No crear pagos, ventas, documentos o perfiles ficticios sobre producción como smoke test.
8. Registrar SHA final, migraciones, switches revisados, proceso de cola/scheduler y responsable de aceptación.

## Respaldo y recuperación

Respaldar en un mismo punto temporal la base y `storage/app/private`, además de archivos de instalación persistentes necesarios para operar. Proteger las copias con control de acceso y cifrado gestionado fuera de esta guía. No incluir `.env`, certificados ni backups en Git.

No usar `migrate:rollback` indiscriminadamente. Algunas migraciones se niegan a revertir si ya hay historial, snapshots, órdenes o documentos dependientes; esa protección evita pérdida de datos. Ante un fallo:

1. Pausar la ventana y operaciones nuevas; identificar workers/scheduler sin detener procesos ajenos.
2. Mantener transporte externo fiscal apagado y no reintentar una operación incierta.
3. Conservar base y archivos; no borrar tablas, snapshots, adjuntos ni filas de historial para hacer pasar un rollback.
4. Preferir un fix forward compatible, revisado y probado sobre copia. Si se requiere restaurar, obtener autorización explícita y restaurar base y archivos del mismo respaldo coordinado, valorando operaciones posteriores.
5. Revalidar SHA, migraciones, permisos, archivos y colas antes de reabrir la instalación.

## Siguiente fase: artefacto de release y actualización ensayada

La instalación limpia de esta guía parte de una copia del árbol local y demuestra que lockfiles, build, migraciones y bootstrap funcionan en Laragon. Para pasar a una fase de release repetible, falta elegir un SHA/tag aprobado y generar un artefacto inmutable desde ese SHA; el ensayo no debe incluir `.env`, `.git`, dependencias locales no declaradas ni datos privados. Registrar el checksum del artefacto, las versiones de herramientas y el resultado de cada comando.

La siguiente fase debe ejecutarse en QA nuevo o en una copia aislada de una versión anterior representativa, con la versión exacta de MySQL/MariaDB y PHP web/CLI del destino. Antes de escribir, Laravel debe confirmar base, versión y motores. Ensayar: instalación desde el artefacto, `migrate:status`, migraciones pendientes, upgrade, autenticación, reversión solo en esquema sin historial dependiente y restauración coordinada de base más `storage/app/private`. No usar un rollback indiscriminado ni borrar la evidencia para lograr que pase.

Para la restauración de archivos de esa fase, usar inicialmente fixtures sintéticos privados; comprobar checksum, permisos, rutas fuera del webroot y que una restauración no mezcla archivos de dos fechas distintas. No copiar a QA certificados, XML, ZIP, PDF o correo de clientes. Para un hosting, validar después el protocolo real de respaldo cifrado y retención con su responsable, sin subir datos locales a servicios externos.

El build local avisó que un chunk supera 500 kB. No bloquea la instalación probada; la fase de artefacto debe medir el tamaño del paquete y revisar división/carga diferida si ese tamaño afecta la experiencia o el límite de publicación. No reducir el aviso global solo para ocultarlo.

La validación de Hostinger/MariaDB, TLS, cron, workers, SMTP y pasarelas pertenece a una ventana QA separada con acceso y autorizaciones explícitas. Hasta entonces, los switches fiscales y de correo deben seguir apagados por defecto, y no se debe anunciar compatibilidad o entrega a proveedores externos a partir de la prueba local.

## Checklist para un piloto y salida comercial

### Puerta técnica del piloto

- [x] Instalación limpia local reproducida desde una copia aislada del árbol de trabajo: dependencias Composer/npm instaladas desde lockfiles, build, migraciones en esquema QA vacío, primer administrador auditado y login/logout HTTP local comprobados; sin `migrate --seed`.
- [x] Comando seguro de bootstrap probado automáticamente y en una base QA local nueva de Laragon; una segunda ejecución quedó bloqueada sin duplicar administrador.
- [x] Dump/restauración de base sintética comprobados en MySQL/InnoDB local y round-trip de un marcador sintético de `storage/app/private` por archivo comprimido con SHA-256 coincidente; recuperación coordinada de datos privados reales y ensayo de upgrade siguen pendientes.
- [ ] Versión exacta de MySQL/MariaDB del hosting probada con migraciones y suites relevantes; InnoDB confirmado.
- [ ] Rutas críticas probadas para el alcance contractual: catálogo, checkout, precios/promociones, reservas, pagos, recojo/entrega, POS/caja si se incluye, servicios/órdenes de trabajo si se incluyen y PDFs comerciales.
- [ ] Pruebas visuales de las pantallas incluidas en contrato en escritorio y móvil, por viewport registrado. Revisar reportes históricos contradictorios contra una ejecución actual; no asumir que una captura antigua certifica el release actual.
- [ ] TLS/dominio, correo realmente configurado y verificado (si se vende), tareas programadas y cada worker supervisado.
- [ ] Política y periodicidad de respaldos, restauración, actualización y respuesta a incidentes aceptadas por escrito.
- [ ] Secretos, cuentas y almacenamiento privado revisados; `APP_DEBUG=false` fuera de desarrollo y directorio privado no publicado.
- [ ] Pagos reales/sandbox, webhooks y reconciliación probados de manera separada si forman parte del piloto. Ninguna prueba con pago real sin aprobación operativa.

### Límites funcionales que deben figurar en la oferta

- La aplicación actual es una instalación por negocio, no una plataforma multitenant.
- La capacidad fiscal local de QA no significa emisión real ni aceptación SUNAT. El transporte de servicios y la activación de producción mantienen los bloqueos documentados.
- Correo de comprobantes QA está limitado a staging/local-only y destinatarios permitidos; no es una oferta de correo transaccional productivo.
- No prometer devoluciones POS, impresoras físicas/ticketeros, paquetes/gratuidades, agenda de servicios, detracciones automatizadas ni otras funciones que los diseños señalan como pendientes.
- El estado de cada capacidad se comprueba para el commit y la instalación contratados; una suite interceptada/simulada no valida al proveedor externo.

### Decisiones para empaquetar y atender clientes

1. Definir cliente ideal, tamaño/volumen esperado y proceso actual que se sustituye.
2. Establecer plan comercial, licencia, límites de soporte, instalación, capacitación y servicios adicionales.
3. Redactar alcance incluido/excluido, condiciones de datos, privacidad, soporte y terminación para revisión profesional.
4. Seleccionar un piloto, criterios medibles de éxito, responsable en negocio y ventana de seguimiento.
5. Acordar un conjunto pequeño de flujos permitidos y un mecanismo de escalamiento. No habilitar módulos adicionales durante el piloto sin revisión.
6. Tras el piloto, registrar defectos y decisiones; abrir ventas generales solo después de cerrar los criterios de salida y repetir la instalación desde un release aprobado.

### Ficha de alcance y operación del piloto

Completar y aprobar esta ficha antes de cotizar o habilitar una instalación para un negocio. Los campos entre corchetes son pendientes; no son valores acordados. Guardar en documentación compartida solo identificadores operativos no sensibles: no anotar contraseñas, tokens, datos completos de clientes ni rutas privadas.

#### Identificación y release

| Campo | Valor acordado |
| --- | --- |
| Negocio piloto | [por definir] |
| Responsable del negocio | [por definir] |
| Responsable técnico/instalación | Propietario del producto: instalación, configuración y capacitación |
| Entorno y proveedor de hosting | [por definir] |
| Dominio de la instalación | [por definir] |
| SHA/tag aprobado | [por definir; comprobar en la instalación] |
| SHA-256 del artefacto entregado | [por definir] |
| PHP web, CLI y workers | [por verificar en el destino] |
| MySQL/MariaDB y motor de tablas | [por verificar en el destino] |
| Ventana del piloto y fecha de revisión | 15 días como plazo base; una extensión requiere acuerdo. Fechas por definir. |

#### Alcance funcional

Marcar cada flujo antes de la instalación y anotar el criterio observable de aceptación. Una casilla sin aprobación se considera fuera del piloto.

| Flujo | Incluir | Excluir | Criterio de aceptación del piloto |
| --- | --- | --- | --- |
| Catálogo público, búsqueda y ofertas | [ ] | [ ] | [por definir] |
| Registro de clientes y verificación de correo | [ ] | [ ] | [por definir] |
| Checkout web y reservas | [ ] | [ ] | [por definir] |
| Métodos de pago y conciliación | [ ] | [ ] | [por definir] |
| Preparación, entrega o recojo | [ ] | [ ] | [por definir] |
| POS, cajas y venta en efectivo | [ ] | [ ] | [por definir] |
| Catálogo/venta de servicios y órdenes de trabajo | [ ] | [ ] | [por definir] |
| PDFs comerciales privados | [ ] | [ ] | [por definir] |
| Facturación electrónica y comunicación externa | [ ] | [ ] | [por definir] |
| Correo transaccional | [ ] | [ ] | [por definir] |

La selección de facturación electrónica, correo, pagos reales u otros servicios externos necesita una autorización y validación separadas. La generación local de QA, `LOCAL-SIM` y las pruebas con transporte interceptado no autorizan emisión, comunicación fiscal ni correo productivo. No incluir en el piloto capacidades que el código o la guía declaran pendientes.

#### Responsables y atención

| Actividad | Responsable nominal acordado | Sustituto/escalamiento | Evidencia de cierre |
| --- | --- | --- | --- |
| Aprobar alcance, acceso y datos del negocio | [por definir] | [por definir] | [por definir] |
| Preparar release e instalación | Propietario del producto | [por definir] | [por definir] |
| Configurar el sistema y capacitar a sus usuarios | Propietario del producto | [por definir] | [por definir] |
| Crear usuarios, roles y asignaciones | Propietario del producto durante la configuración; quién autoriza las cuentas queda por definir | [por definir] | [por definir] |
| Configurar catálogo, sede, almacén e inventario inicial | Propietario del producto configura con datos y cantidades confirmados por el negocio | [por definir] | [por definir] |
| Revisar operaciones diarias y conciliación | [por definir] | [por definir] | [por definir] |
| Revisar respaldos y restauración | [por definir] | [por definir] | [por definir] |
| Recibir incidentes y decidir pausa/reapertura | [por definir] | [por definir] | [por definir] |

Definir aparte horario, canal, severidades y tiempo objetivo de respuesta. No anunciar disponibilidad, soporte 24/7 ni tiempos de recuperación hasta acordarlos y demostrar que el procedimiento puede cumplirlos.

Los cambios que el cliente solicite durante el piloto pueden generar un costo adicional. Antes de empezar cada cambio, distinguir si es corrección de un defecto del alcance aprobado o una ampliación/cambio solicitado; para lo segundo, definir impacto, precio y autorización por escrito. El monto y quién aprueba cada solicitud todavía están por definir.

#### Métricas y puerta de salida

| Indicador | Fuente y forma de medir | Objetivo acordado | Resultado/evidencia |
| --- | --- | --- | --- |
| Instalación y login | Checklist del release, navegador y logs sanitizados | [por definir] | [por completar] |
| Checkout completado sin duplicados | Conteo de solicitudes/pedidos y revisión de idempotencia | [por definir] | [por completar] |
| Reservas e inventario conciliados | Reporte de movimientos y saldo por almacén | [por definir] | [por completar] |
| Pagos conciliados | Registros financieros y procedimiento del método incluido | [por definir] | [por completar] |
| Incidentes bloqueantes/altos abiertos | Registro de incidentes y severidad acordada | [por definir] | [por completar] |
| Respaldo restaurable | Ensayo aislado de base y archivos privados del mismo corte | [por definir] | [por completar] |
| Uso y aceptación del negocio | Método acordado con el negocio | [por definir] | [por completar] |

El piloto termina con una decisión explícita de continuar, corregir o detener. Adjuntar SHA desplegado, fecha, alcance probado, resultados medidos, limitaciones y aceptación del responsable; una prueba local o un reporte histórico no reemplaza esas evidencias del destino.

#### Decisiones que debe cerrar el propietario

- Precio, licencia, forma de cobro, renovaciones y qué se considera una instalación incluida.
- Límites de usuarios, sedes, almacenes, productos, pedidos y soporte que se ofrecerán.
- Quién es responsable de los datos, qué datos se importan, cuánto se retienen y cómo se atienden exportación, corrección y eliminación.
- Quién opera pagos, conciliaciones, reembolsos y cierre de caja; el software no transfiere esas responsabilidades.
- Canal/horario de soporte, severidades, escalamiento y política de actualizaciones.
- Si correo, pasarelas o emisión fiscal se ofrecerán en una fase posterior, con validación del proveedor y revisión contable/legal correspondiente.
- Condiciones de aceptación, suspensión y terminación del piloto y tratamiento de respaldos al finalizar.

No marcar una decisión como aprobada por el solo hecho de que exista un campo configurable o un módulo visible. Registrar quién la aprobó y la evidencia aplicable en el documento operativo acordado, sin incluir secretos en el repositorio.

## Bloqueos y pendientes conocidos

- El bootstrap y login se comprobaron con una copia temporal y una base sintética local; aún faltan el despliegue en un hosting específico y el procedimiento de recuperación de credenciales de una instalación existente.
- Se probó un candidato ZIP local con assets del commit `c63c7a3578738862172e7fe042a2a4b9b9c38073`, SHA-256 `CDBE13B12007449E3125C33CC7261E40504D93031D68D0D671F43FC4A7E902DC`. Antes de distribuirlo, el propietario debe aprobar ese contenido, conservar/verificar su SHA-256, definir una firma o canal de publicación y comprobar el artefacto que finalmente se entregue.
- La revisión de navegador local autenticada del 2026-12-27 cubrió dashboard, servicios, órdenes de trabajo y las tres secciones de Facturación en una instalación sintética aislada, a 1280×900 y 390×844. Los estados poblados y las sesiones de otros roles siguen pendientes. El dashboard recibió un ajuste responsive para mostrar sus cuatro pestañas en cuadrícula en móvil y en fila desde `sm`.
- La guía ahora evita ejecutar el build dos veces durante una instalación: se genera por artefacto antes de configurar la base y se repite únicamente si cambian fuentes/assets frontend.
- Debe verificarse la compatibilidad de MariaDB/hosting exactos y completar el ensayo de instalación/restauración en el destino comercial antes de prometer soporte.
- Los reportes de QA y despliegue son cortes fechados; algunos docs mantienen estados visuales diferentes. No afirmes la revisión de órdenes de trabajo, Facturación o correo como completa sin evidencia asociada al release y viewport actual.
- El setup fiscal real y la aceptación SUNAT no quedan listos por esta guía. Mantener transporte y producción deshabilitados hasta una etapa de habilitación aprobada aparte.
- Oferta, precios, licencia, onboarding, soporte, política de datos y contrato todavía requieren decisión del propietario.

## Fuentes internas

- [`AGENTS.md`](../AGENTS.md): invariantes del proyecto y criterios de trabajo.
- [`docs/README.md`](README.md): mapa documental.
- [`docs/DESPLIEGUE_SERVICIOS_Y_PERFILES_TRIBUTARIOS.md`](DESPLIEGUE_SERVICIOS_Y_PERFILES_TRIBUTARIOS.md): orden de despliegue, migraciones, respaldos y recuperación del corte de servicios/perfiles.
- [`docs/CIERRE_TECNICO_FACTURACION_Y_PHP85_LARAVEL13.md`](CIERRE_TECNICO_FACTURACION_Y_PHP85_LARAVEL13.md): versiones/plataforma y detalle de colas y pruebas del corte de facturación.
- [`docs/POS_DISENO_TECNICO.md`](POS_DISENO_TECNICO.md): alcance y límites de POS/caja.
- [`docs/PERFILES_TRIBUTARIOS_Y_SERVICIOS_DISENO.md`](PERFILES_TRIBUTARIOS_Y_SERVICIOS_DISENO.md): capacidades y fases fiscales/servicios.
- [`docs/FACTURACION_ELECTRONICA_QA_LOCAL_ONLY.md`](FACTURACION_ELECTRONICA_QA_LOCAL_ONLY.md) y [`docs/FACTURACION_CORREO_QA.md`](FACTURACION_CORREO_QA.md): límites de QA local-only y correo de pruebas.

## Revisión visual local de instalación aislada — 2026-12-27

Se levantó una instalación local nueva en `http://127.0.0.1:8034/` con `APP_ENV=testing`, una base SQLite exclusiva en `storage/framework/testing/lubristore_visual_review_20261227.sqlite` y almacenamiento de sesión/cache separado por archivo. La conexión efectiva fue comprobada desde Laravel con `db:show`: SQLite 3.54.1, archivo exacto anterior y 93 tablas tras aplicar las migraciones únicamente a esa base vacía. Los switches de facturación electrónica, `local_only`, correo QA y resúmenes Beta quedaron deshabilitados; no se inició worker ni se habilitó comunicación externa. El acceso se hizo con el administrador local de la instalación aislada.

La navegación autenticada permitió revisar el dashboard, `/admin/services`, `/admin/service-work-orders`, `/admin/billing` y la pestaña de solicitudes pendientes. Catálogo, órdenes de trabajo, comprobantes, solicitudes y resúmenes mostraron estados vacíos; no se crearon servicios, ventas, pagos, documentos, trabajos ni perfiles. Se confirmó que el detalle técnico de Facturación está cerrado inicialmente y que las solicitudes distinguen datos registrados de bloqueos.

Defectos visuales reproducibles y corregidos en esta revisión: el dashboard mostraba `Stock reservado 0` junto a `▼ NaN% vs. periodo anterior` cuando no había base comparable, y su pestaña «Operaciones» quedaba parcialmente cortada en móvil. Los valores no comparables ahora muestran `Sin base de comparación`; los porcentajes finitos conservan dirección y redondeo. La navegación del dashboard usa dos columnas en móvil y mantiene la fila en escritorio. Se añadió una regresión focalizada al formateador, pasó `node --test tests/js/dashboardComparison.test.mjs` (2 pruebas) y `npm run build` terminó. Vite mantuvo sus avisos de chunk superior a 500 kB y datos Browserslist desactualizados. No se crearon operaciones para probar estados poblados.

La revisión inicial y la comprobación posterior al primer build se realizaron en el viewport de escritorio disponible de 1920×1080. Después se verificó la pestaña nativa de Chrome, identificada por la URL local exacta `http://127.0.0.1:8034`, con el Device Toolbar en **1280×900** y **390×844**. En ambos tamaños se revisaron `/admin/dashboard`, `/admin/services`, `/admin/service-work-orders` y las tres pestañas de `/admin/billing`. A 1280×900, encabezados, filtros, acciones y estados vacíos se mantuvieron dentro de la página; tras el ajuste, el dashboard conservó sus pestañas en una fila. A 390×844, el menú administrativo abre como panel lateral, las pestañas de Facturación quedan completas en columna, los filtros se apilan y las cuatro pestañas del dashboard se ven completas en una cuadrícula de dos columnas. No se observó desbordamiento horizontal de página en la revisión final.

La base sintética no contiene registros de servicios, órdenes, comprobantes, solicitudes ni resúmenes. Por eso se comprobaron los estados vacíos, filtros y controles visibles, pero no filas pobladas, paginación efectiva, modales de detalle o acciones sobre documentos. No se crearon operaciones para poblarlos ni se probaron sesiones de cajero/técnico u otros roles. Esta revisión visual local tampoco sustituye pruebas de concurrencia MySQL, SMTP, proveedor fiscal ni validación en Hostinger.

## Continuación de revisión de estados vacíos y permisos — 2026-12-27

Se reutilizó la instancia local autenticada identificada por `http://127.0.0.1:8034`, sin adjuntarse a una ventana de origen desconocido. El proceso se inició con variables de entorno propias de esa ejecución: `APP_ENV=testing`, SQLite en el archivo QA anterior, sesión y caché por archivo, cola síncrona, módulo electrónico deshabilitado, `local_only=false`, Beta de resúmenes deshabilitado y correo QA deshabilitado. Laravel volvió a confirmar la ruta efectiva del archivo y SQLite 3.54.1; la inspección agregada mostró una sola cuenta administrativa y cero servicios, pedidos y órdenes de trabajo. No se escribieron registros de negocio.

En `/admin/services` se revisaron escritorio y teléfono: búsqueda, filtro de estado, estado vacío y formulario de alta. El modal en móvil desplazó su contenido verticalmente y mantuvo sus acciones alcanzables; se cerró con Cancelar, sin guardar. En `/admin/service-work-orders` se revisaron bandeja, filtros y formulario de autorizaciones en ambos viewports; no había sedes, técnicos autorizados ni trabajos para mostrar, y no se otorgaron permisos. En `/admin/billing` se revisaron las pestañas Comprobantes, Solicitudes pendientes y Resúmenes diarios: filtros apilados en móvil, estados vacíos y alcance técnico cerrado inicialmente. No se abrió ni confirmó la preparación de un resumen. A 1280×900 y 390×844 no se observó desbordamiento horizontal de página.

La comprobación visual solo cubre la sesión administrativa y estados vacíos. La base no tenía cuentas de Facturación, Tesorería, técnico o cliente ni documentos para probar detalle, paginación, acciones o filtrado con filas reales. La autoridad se contrastó además con las pruebas existentes: `can_access_billing` permite lectura a administración activa y Facturación activa; las acciones de generación fiscal están reservadas a Facturación activa. `ServiceWorkOrdersTest` cubre aislamiento, ejecución por técnico autorizado y privacidad de notas/datos financieros; `ReceiptBillingTest` cubre acceso al buzón de Facturación y rechazo a cliente, Tesorería y Facturación inactiva. En esta continuación se ejecutaron ambas clases con PHPUnit sobre SQLite `:memory:`: 18 pruebas y 204 assertions aprobadas. Este resultado no acredita inspección visual bajo esas otras sesiones. No se repitió el build, no se iniciaron workers y no hubo llamadas externas.

## Revisión visual con registros sintéticos aislados — 2026-12-27

Por autorización del propietario se cargaron fixtures exclusivamente en `storage/framework/testing/lubristore_visual_review_20261227.sqlite`. Laravel confirmó que la conexión efectiva y `PRAGMA database_list` apuntaban a ese archivo, con SQLite 3.54.1. El módulo electrónico, `local_only`, resúmenes Beta y correo QA permanecieron deshabilitados. Los fixtures consisten en una sede, un servicio activo de S/ 85.50, dos pedidos solo de servicio con una orden de trabajo cada uno, líneas `not_started` y un técnico QA sintético asignado a la sede. El pedido #1 tiene un registro de pago aprobado sintético para presentar el control de habilitación; el pedido #2 permanece pendiente. Ese registro no representa un cobro real. No se crearon documentos fiscales, resúmenes, envíos, jobs, reservas ni movimientos de inventario.

Se revisaron `/admin/services`, `/admin/service-work-orders` y `/admin/billing` en Device Toolbar de Chrome a **1280×900** y **390×844**, dentro de la sesión administrativa local. El catálogo mostró la tarjeta poblada y el formulario de edición; se cerró con Cancelar y el servicio siguió igual. La bandeja mostró los dos trabajos. El detalle del pedido #2 indicó que la ejecución está bloqueada hasta comprobar pago completo y autorización técnica; no ofreció inicio. El detalle del pedido #1 reflejó el pago sintético aprobado y mostró “Iniciar servicio”; no se pulsó ni se cambió estado. Los datos internos de vehículo/notas se vieron en la sesión administrativa y el texto de la pantalla indica que no se agregan al seguimiento del cliente.

Facturación mantuvo sus pestañas completas en columna a 390×844 y el bloque técnico cerrado inicialmente. La pestaña Solicitudes pendientes mostró ambos pedidos sintéticos como solicitudes de boleta aún no preparadas y con datos pendientes. Comprobantes y resúmenes quedaron sin filas, coherentes con cero documentos y resúmenes en la base. La URL conservó `?tab=summaries` al recargar. No se observó desbordamiento horizontal de la página en los viewports revisados.

Durante la inspección del navegador no se cambiaron estados, pagos, inventario, ejecución ni configuración. Solo se usó el rol administrativo; no se inició sesión visual como técnico, Facturación, Tesorería o cliente, por lo que sus pantallas no quedan verificadas en esta corrida. No se ejecutaron acciones de inicio/finalización, no se preparó un resumen ni se generó un documento fiscal. Los registros sintéticos locales permanecen disponibles para siguientes pruebas; no son datos de Hostinger ni de producción.

## Corrección del ranking de productos en pedidos de servicios — 2026-12-27

La vista poblada del dashboard mostró `1 un.` en «Productos más vendidos (Top 5)» aunque el pedido aprobado de QA contenía únicamente una línea de servicio, sin `product_id`. La consulta agrupaba `order_items` tras un `LEFT JOIN` a productos y dejaba pasar esa línea como un producto sin nombre. Ahora el ranking filtra líneas sin producto; el indicador general «Unidades vendidas» conserva su contrato y sigue contando las unidades del pedido.

Se añadió `test_top_products_excludes_service_only_order_lines` y se amplió la regresión del pedido mixto. El caso solo de servicio comprueba que `sales.top_products` sea `[]` y el total general sea `1`; el caso mixto comprueba que solo el producto aparezca en el ranking con `2` unidades, mientras el indicador general cuenta `3`. `ManagementDashboardTest` pasó en SQLite `:memory:` con PHP 8.5.13 (26 pruebas, 95 assertions); también pasaron `php -l`, Pint y `git diff --check`. El bootstrap de PHPUnit del checkout no supera su comprobación `is_readable()` en este entorno, así que se ejecutó la clase con Composer precargado, `--no-configuration` y las variables de prueba explícitas; la base fue SQLite en memoria, no la instancia QA persistente.

Después de recargar la sesión administrativa local `http://127.0.0.1:8034/admin/dashboard`, el ranking mostró «Sin datos» y el total general mantuvo `1`. Se observó en **1280×900** y **390×844**; no se alteraron pedidos, pagos, stock ni estados en la interfaz. En la vista móvil se detectó además que la leyenda del gráfico «Ventas reconocidas» rebasaba el borde de su tarjeta. Se cambió solo ese gráfico para colocar la leyenda abajo y alinearla al inicio; los demás gráficos conservan sus opciones. Pasaron el test JS existente y `npm run build`. En una revisión posterior al build, se recargó la misma URL local y se comprobó el ranking «Sin datos» con el total general `1`; la leyenda quedó dentro de la tarjeta en **390×844** y **1280×900**, sin recortes visibles. No se alteraron datos desde la interfaz. Esta revisión cubre el dashboard local y el gráfico corregido; no certifica otras páginas ni el despliegue de QA remoto.

## Revalidación del candidato de instalación — 2026-12-27

Desde `fix/dashboard-service-only`, commit `c63c7a3578738862172e7fe042a2a4b9b9c38073`, se creó un archivo fuente con `git archive` y se incluyó el `public/build` del mismo estado compilado. El archivo fuente tuvo SHA-256 `D261C5051E0E725FEFDD6BB06E3BA12AB9B516AD7866142FFCA5B0BA8C0C76D0`; el ZIP candidato tuvo SHA-256 `CDBE13B12007449E3125C33CC7261E40504D93031D68D0D671F43FC4A7E902DC`. El contenido extraído tuvo 1,278 archivos, incluidos 68 archivos de build; los 67 entries del manifest apuntan a assets existentes. No se incluyeron `.env` real, `vendor`, `node_modules`, `storage/app/private`, claves, certificados ni logs. El candidato permanece como artefacto QA local ignorado por Git, no publicado ni firmado.

En una extracción separada del ZIP, `composer install --no-dev --prefer-dist --optimize-autoloader` terminó desde `composer.lock`; `composer check-platform-reqs --no-dev` pasó en PHP 8.5.13. Laravel reportó 13.43.0. Se creó un `.env` temporal únicamente dentro de esa extracción, con SQLite aislada, mailer de log y facturación electrónica, local-only, Beta y correo QA apagados. Antes de migrar, Laravel verificó el archivo SQLite nuevo `storage/framework/testing/release_candidate_c63c7a3.sqlite`, SQLite 3.54.1 y cero tablas. Las 106 migraciones quedaron en estado `Ran`. El paquete respondió HTTP 200 a `GET /login` en `127.0.0.1:8035`; el proceso iniciado para esa comprobación se detuvo y el puerto quedó sin listener. No se creó una cuenta ni se inició sesión.

Este ensayo acredita instalación limpia del candidato en SQLite, no actualización de una instalación existente ni restauración coordinada de una base con archivos privados. El commit del dashboard no añade migraciones, así que no se ejecutó rollback. Tampoco prueba MariaDB ni la versión exacta del hosting; esa compatibilidad y el ensayo de upgrade/restauración siguen pendientes.

En el primer intento de continuación, el sandbox sin acceso ampliado agotó el tiempo al consultar únicamente `127.0.0.1:3306` desde Laravel; no se escribió ni se probó otro destino. La vista de procesos/puertos de ese contexto restringido no encontró el servicio, y la consulta del Service Control Manager fue denegada. Ese resultado describió la limitación del primer intento, no una indisponibilidad confirmada del MySQL de Laragon; el resultado posterior con acceso local autorizado se registra abajo.

### Resultado final del preflight y migración MySQL del candidato — 2026-12-27

Al repetir el preflight con acceso aprobado al MySQL local de Laragon, Laravel confirmó `127.0.0.1:3306`, host `DESKTOP-7T9STPB`, MySQL 8.4.3 e InnoDB. Antes de escribir, `SELECT DATABASE()` confirmó como destino `lubristore_release_upgrade_c63c7a3_20261227_test`; el esquema acababa de crearse para este ensayo y tenía cero tablas. No se usó ninguna otra base.

Las migraciones del candidato se aplicaron sin error. La comprobación posterior, desde Laravel contra el mismo destino, contó 106 migraciones registradas de 106 archivos y 93 tablas, todas InnoDB. Una segunda ejecución de `php artisan migrate --force` informó `Nothing to migrate`. El diff de `ad9cd69f901356688c69c72ecaf560ef774a3149` a `c63c7a3578738862172e7fe042a2a4b9b9c38073` no contiene cambios en migraciones ni en lockfiles Composer/npm. Esto completa el ensayo de instalación limpia y repetición idempotente del paquete en MySQL local, además del ensayo previo en SQLite. No hubo migración nueva en el cambio del dashboard, por lo que no se ejecutó rollback.

También se exportó el esquema QA local a `storage/framework/testing/release_candidate_c63c7a3/candidate-schema-backup-20261227.sql` (SHA-256 `98986CB38DAF23F24F7FE10A6811000E3245955D091E5B3EDBFDB0D7B48E7F1F`) y se restauró en `lubristore_release_restore_c63c7a3_20261227_test`, creado solo después de que Laravel verificó el servidor local y que el destino no existía. Laravel confirmó después que la conexión efectiva apuntaba a ese destino. Origen y restauración tuvieron 93 tablas InnoDB, 110 filas en total, 106 filas de `migrations` y ningún conteo distinto. Las tablas con filas fueron `branches` (1), `business_tax_profile_controls` (1), `migrations` (106), `product_review_settings` (1) y `warehouses` (1); no se crearon usuarios ni pedidos. Después de esa comparación se añadió en la copia restaurada una página sintética no publicada; al ejecutar ahí `php artisan migrate --force` con el candidato, Laravel informó `Nothing to migrate` y el registro siguió presente. Esto verifica round-trip de base limpia y conservación de un marcador ante una migración repetida, no una actualización desde una copia representativa de una versión anterior ni una restauración coordinada con archivos privados reales. Tampoco es una prueba en MariaDB o en el hosting; esos casos requieren sus entornos autorizados.

### Candidato de instalación desde el `main` local integrado — 2026-12-27

Se preparó un ZIP desde el commit local `e92b4ae3ca8711d06ef44c823fc2237d1002854e`. El frontend y los lockfiles no cambiaron respecto del build ya verificado en `c63c7a3578738862172e7fe042a2a4b9b9c38073`, así que se reutilizaron sus assets aprobados en vez de repetir el build. El paquete quedó con 1,275 archivos, incluidos 68 assets de build; las 67 entradas del manifest tienen sus archivos. Se excluyeron los tres scripts QA versionados de `storage/framework/qa_*`, `.env` real, dependencias locales y archivos privados. El escaneo no encontró certificados, llaves, bases, logs ni otros artefactos privados; al extraer el ZIP, los 1,275 hashes coincidieron.

El ZIP local `storage/framework/testing/release_candidate_e92b4ae_20261227/lubristore-e92b4ae.zip` tiene SHA-256 `D98008C25BD0E74A3A6553917AD707D474409F5D99EB1EF5F14BF69869383B0A`; `public/build/manifest.json` tiene SHA-256 `66B89BF22EA371C549654058AE8E37B019EB5EBE719A0EABADD671A7B15C6534`. Es un candidato para revisión, local e ignorado por Git; no está firmado, publicado ni aprobado para instalación comercial. La compatibilidad específica con Hostinger/MariaDB y la validación del SHA desplegado siguen pendientes.
