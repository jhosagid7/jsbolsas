# Reglas del Proyecto (JSBolsas Pro)

## Aislamiento Estricto de Proyectos (REGLA CRÍTICA)
- **Identidad Exclusiva:** Este directorio (C:\laragon\www\jsbolsas) pertenece ÚNICA Y EXCLUSIVAMENTE a **JSBolsas Pro** (Sistema Industrial de Fábrica de Bolsas, Báscula, Costos de Resina, Fórmulas de Mezcla, Máquinas y App Móvil de Operarios).
- **Prohibición de Mezcla:** NUNCA se debe aplicar lógica comercial de Punto de Venta de **JSPOS Sales** que altere el flujo industrial de este sistema.
- **Control de Contexto:** El agente NUNCA debe cambiar de proyecto por iniciativa propia. Solo el usuario indicará explícitamente cuándo cambiar de proyecto.

## Reglas de Despliegue y Acceso al VPS
- **Edición de Código Prohibida en VPS:** Queda terminantemente PROHIBIDO editar manualmente archivos de código PHP/Blade directamente sobre el servidor VPS de producción. Todo cambio de código se desarrolla en local (`C:\laragon\www\jsbolsas`) y viaja exclusivamente vía Git (`Local -> GitHub -> VPS`).
- **Acceso SSH Permitido para Despliegue y Entorno:** SÍ está permitido conectarse al VPS por SSH (usando las credenciales de `C:\laragon\www\jspos-sales\DATOS_SERVIDOR_Y_ECOSISTEMA.txt`, sin imprimir jamás contraseñas ni tokens en pantalla o logs) únicamente cuando el usuario autorice el despliegue o para:
  1. Desplegar cambios desde GitHub (`git pull`, `php artisan migrate --force`, `php artisan optimize:clear`).
  2. Configurar variables de entorno en `/var/www/jsbolsas/.env` (ej. `CLOUD_SYNC_TOKEN`, `POS_SYNC_TOKEN`) y verificar logs o estado de la base de datos.

## Protocolo de Confirmación Previa Obligatoria
- Basta con **UNA confirmación global por tarea o plan** cubriendo:
  1. **Ruta exacta del proyecto** (`C:\laragon\www\jsbolsas`).
  2. **Base de datos y entorno** (desarrollo/pruebas locales `php artisan test`).
- Una vez aprobada la tarea, no se debe preguntar comando por comando. Solo se requiere confirmación adicional si aparece una duda real de negocio o antes de un despliegue a producción.

## Pruebas Obligatorias (TDD y Verificación)
- **Ejecución y Creación de Pruebas Obligatoria:** En cada modificación de código, corrección de errores o nueva funcionalidad, el agente **DEBE** escribir y ejecutar pruebas unitarias, de integración o de regresión en Laravel (`php artisan test`) para validar empíricamente que los cambios funcionan correctamente y no rompen ninguna regla del negocio.
- **Validación Final:** Ninguna tarea se considerará finalizada sin haber ejecutado las pruebas correspondientes y mostrado los resultados limpios al usuario.
