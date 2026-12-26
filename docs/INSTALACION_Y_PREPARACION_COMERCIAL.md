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

`.env` del checkout no se modificó. La evidencia sigue siendo local y sintética: no demuestra compatibilidad con otra versión de MySQL/MariaDB, una actualización de instalación existente, ni configuración o despliegue en hosting.

## Configuración de usuarios y negocio

Una instalación debe completarse con datos propios autorizados: negocio y contacto, sedes, almacenes, catálogo, precios, disponibilidad, métodos de entrega y recepción de pagos. No copiar el perfil tributario ni los datos del emisor de otra instalación.

El rol `admin` no implica permiso de cajero, Tesorería, Facturación o técnico. Los accesos operativos se asignan de forma explícita según los flujos y permisos vigentes. Para el primer administrador utiliza el comando protegido descrito arriba; no uses el seeder de demostración.

Antes de invitar al negocio piloto, comprobar que el correo y enlaces apuntan al dominio correcto, cuentas de personal están activas y los roles mínimos pueden hacer su trabajo sin privilegios implícitos. Los datos del cliente final deben estar aislados por la instalación.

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

## Bloqueos y pendientes conocidos

- El bootstrap y login se comprobaron con una copia temporal y una base sintética local; aún faltan el despliegue en un hosting específico y el procedimiento de recuperación de credenciales de una instalación existente.
- La copia de instalación se construyó desde el árbol local, no desde un tag/artefacto inmutable revisado. Antes de vender o instalar, repetir desde el artefacto exacto que se entregará.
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
