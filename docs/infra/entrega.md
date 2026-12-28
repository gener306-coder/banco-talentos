# Entrega de la plataforma a la institución

Guía para pasar el Banco de Talentos de las cuentas personales de quien lo desarrolló a cuentas institucionales.

- **Partes 1 a 3 y 7:** las pueden leer la dirección y el área de TI sin conocimientos técnicos.
- **Partes 4 a 6:** son para la persona que hará la migración. Complementan el [runbook del piloto](runbook-pilot.md); no lo repiten.

> **Este documento no contiene contraseñas ni claves, y no deben agregarse aquí.** El repositorio es público. Los secretos se entregan con un gestor de contraseñas, nunca por correo ni por mensajería.

## 1. En resumen

- La plataforma no depende de las cuentas actuales: se **reinstala** en cuentas de la institución y se copian los datos.
- No se recomienda ceder la cuenta personal de AWS. Está ligada a una persona y a su forma de pago, y pertenece a una organización de AWS administrada por otra cuenta. Sus créditos no deben contarse para la institución.
- El sitio actual sigue disponible hasta el corte. Durante la copia final de datos hay una pausa del servicio.
- Costo de operación: unos US$33 al mes más impuestos, con todo encendido ([plan técnico](pilot-aws-plan.md)).

**Conviene migrar antes de registrar alumnos reales.** Sin datos que conservar se instala desde cero y se omite la parte 5.

## 2. Qué se entrega

| Pieza | Hoy | Destino | Cómo |
|---|---|---|---|
| Código y documentación | Repositorio en una cuenta personal de GitHub | Organización institucional de GitHub | Transferir el repositorio |
| Servidor, base de datos y archivos | Cuenta personal de AWS, región `us-east-2` | Cuenta de AWS de la institución | Reinstalar y copiar los datos |
| Dirección web | Subdominio de un dominio personal en Hostinger | Subdominio institucional | TI crea los registros DNS |
| Envío de correos | Cuenta personal de Resend | Cuenta institucional de Resend | Verificar el nuevo dominio y crear otra clave |
| Cuenta de Administrador | Persona que desarrolló el sistema | Persona encargada | Crear la nueva cuenta y desactivar la anterior |
| Clave de cifrado (`APP_KEY`) | Gestor de contraseñas y AWS | Gestor de contraseñas institucional | Entrega directa y segura |

**`APP_KEY` es la pieza más delicada.** Cifra el número de seguro social y la póliza de los alumnos: sin ella, esos datos no se pueden recuperar, ni siquiera desde un respaldo.

## 3. Antes de empezar

La institución necesita:
- [ ] Una **persona encargada** y una suplente, con conocimientos básicos de AWS, GitHub y Linux.
- [ ] Un **correo de área** (por ejemplo, `sistemas@…`) para abrir todas las cuentas, no el de una persona.
- [ ] Una **forma de pago** institucional para AWS.
- [ ] El **subdominio** y un contacto de TI que pueda crear registros DNS.
- [ ] Un **gestor de contraseñas** institucional.
- [ ] La revisión del **área jurídica**: responsable de los datos, aviso de privacidad y autorización para transferirlos.

Quien entrega debe dejar integrado en `main` todo el trabajo pendiente y confirmar que el CI pasa.

## 4. Instalar en las cuentas nuevas

### 4.1 GitHub
1. Transfiere el repositorio (**Settings → General → Transfer ownership**). Revisa después los colaboradores y las reglas de protección de `main`.
2. Haz un **clon nuevo** para trabajar. No copies la carpeta de la persona anterior: contiene el `terraform.tfstate` de `bootstrap/` de la cuenta vieja y Terraform intentaría operar sobre esos recursos.
3. Revisa los entornos `pilot-plan` y `pilot`: sus variables deben apuntar a la cuenta nueva y el revisor obligatorio debe ser la persona encargada ([runbook §4](runbook-pilot.md#4-github-entornos-y-variables)).

Desde la transferencia, los despliegues hacia la cuenta vieja dejan de funcionar, porque AWS autoriza al repositorio por su propietario. El sitio actual sigue en línea.

### 4.2 AWS, correo y primer despliegue
Sigue el runbook con estos ajustes:

| Paso del runbook | Ajuste para la entrega |
|---|---|
| [§1 Cuenta y bootstrap](runbook-pilot.md#1-cuenta-de-aws-y-bootstrap-una-sola-vez) | En la cuenta nueva, con el nuevo `<owner>/banco-talentos`. Activa MFA y la alerta de presupuesto |
| [§2 Secretos](runbook-pilot.md#2-secretos-que-no-pasan-por-terraform) | **Si se copian datos, carga la `APP_KEY` actual; no generes otra.** Si se empieza sin datos, genera una nueva |
| [§3 Resend y DNS](runbook-pilot.md#3-resend-y-dns-en-hostinger) | Con la cuenta y el dominio institucionales. Los registros los crea TI en su DNS |
| [§4 GitHub](runbook-pilot.md#4-github-entornos-y-variables) | `PILOT_DOMAIN` es el nuevo subdominio y `PILOT_ACME_EMAIL`, el correo de área |
| [§5 Primer despliegue](runbook-pilot.md#5-primera-ami-y-primer-despliegue) | Construye la AMI en la cuenta nueva y despliega |
| [§6 Catálogo y Administrador](runbook-pilot.md#6-catálogo-de-habilidades-y-primer-administrador) | Solo si se empieza sin datos |

No hay que cambiar código por el dominio: la dirección, los correos y las cookies se configuran a partir de `PILOT_DOMAIN`.

### 4.3 Textos legales
Con los datos que entregue el área jurídica, completa `frontend/src/legal/legalConfig.ts` (responsable, domicilio, contacto para derechos ARCO y proveedores), ejecuta las pruebas y vuelve a construir y desplegar.

## 5. Copiar los datos

Omite esta parte si se empieza sin datos.

> **Qué está probado.** La exportación y la restauración se ensayaron en local el 15 de diciembre de 2026, con PostgreSQL 17 y datos ficticios: coincidieron los conteos de las tablas revisadas. **Falta ensayarlas entre dos cuentas de AWS.** Haz un ensayo completo antes de fijar la fecha del corte.

No sirve compartir el snapshot de RDS: está cifrado con la llave administrada por AWS (`aws/rds`), que no se puede compartir con otra cuenta. Por eso se exporta con `pg_dump`.

En los comandos, `vieja` y `nueva` son perfiles de AWS CLI de cada cuenta (`aws login --profile vieja`). Usa un equipo con **disco cifrado**: los archivos contienen datos personales.

**1. Cerrar el sitio actual y exportar la base.** Desde aquí nadie puede usar la plataforma.

```bash
$ aws ssm start-session --profile vieja --region us-east-2 --target <instancia_vieja>
$ sudo -i bash
# bt-artisan down --retry=30
# systemctl stop bt-queue@videos bt-queue@default
# umask 077; set -a; . /run/banco-talentos/.env; set +a
# export PGPASSWORD="$DB_PASSWORD" PGSSLMODE=require
# pg_dump -h "$DB_HOST" -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc --no-owner --no-acl --no-comments -f /root/entrega.dump
# sha256sum /root/entrega.dump
# aws s3 cp /root/entrega.dump "s3://$AWS_BUCKET/entrega/entrega.dump" && rm /root/entrega.dump
```

Antes de detener las colas, confirma que no haya videos en proceso.

**2. Pasar la base y los archivos a la cuenta nueva.** Se excluye `caddy/`, porque el dominio nuevo usa otro certificado.

```bash
$ mkdir -m 700 entrega-datos
$ aws s3 sync s3://<bucket_viejo> entrega-datos --exclude 'caddy/*' --profile vieja --region us-east-2
$ sha256sum entrega-datos/entrega/entrega.dump        # debe coincidir con el paso 1
$ aws s3 sync entrega-datos s3://<bucket_nuevo> --profile nueva --region us-east-2
```

**3. Restaurar en la instancia nueva.** **Borra todo el contenido de la base de destino:** comprueba antes que estás en la cuenta nueva.

```bash
$ aws ssm start-session --profile nueva --region us-east-2 --target <instancia_nueva>
$ sudo -i bash
# umask 077; set -a; . /run/banco-talentos/.env; set +a
# echo "$APP_URL"                                     # debe ser el dominio NUEVO
# export PGPASSWORD="$DB_PASSWORD" PGSSLMODE=require
# bt-artisan down --retry=30
# systemctl stop bt-queue@videos bt-queue@default
# aws s3 cp "s3://$AWS_BUCKET/entrega/entrega.dump" /root/entrega.dump
# psql -h "$DB_HOST" -U "$DB_USERNAME" -d "$DB_DATABASE" -v ON_ERROR_STOP=1 -c 'DROP SCHEMA public CASCADE; CREATE SCHEMA public;'
# pg_restore -h "$DB_HOST" -U "$DB_USERNAME" -d "$DB_DATABASE" --no-owner --no-acl --no-comments --exit-on-error --single-transaction /root/entrega.dump
# bt-artisan migrate --force
# systemctl restart bt-boot php8.4-fpm caddy bt-queue@videos bt-queue@default
# bt-artisan up
# rm /root/entrega.dump
```

**4. Comparar los conteos** en ambas bases antes de dar por buena la copia:

```sql
SELECT (SELECT count(*) FROM users) AS cuentas, (SELECT count(*) FROM institutions) AS instituciones,
       (SELECT count(*) FROM companies) AS empresas, (SELECT count(*) FROM students) AS alumnos,
       (SELECT count(*) FROM student_social_security) AS seguros, (SELECT count(*) FROM linkage_requests) AS solicitudes,
       (SELECT count(*) FROM institution_videos) AS videos;
```

Las personas conservan su contraseña, pero deben volver a iniciar sesión en la dirección nueva.

**Si algo falla,** el sitio anterior sigue intacto: en la instancia vieja ejecuta `systemctl start bt-queue@videos bt-queue@default` y `bt-artisan up`.

## 6. Comprobar y cerrar

### Comprobaciones en el sitio nuevo
- [ ] `infra/scripts/smoke.sh https://<dominio_nuevo>` pasa.
- [ ] Entran los cuatro roles: Administrador, Institución, Empresa y Secretaría.
- [ ] La institución ve el **número de seguro social** de un alumno. Confirma que la `APP_KEY` es la correcta.
- [ ] Se descarga un comprobante y se reproduce un video.
- [ ] «Olvidé mi contraseña» entrega el correo desde el dominio nuevo.
- [ ] Una vinculación de prueba funciona de principio a fin.
- [ ] La persona encargada hizo sola un despliegue, una pausa y una reanudación.
- [ ] Existe un respaldo automático de la base en la cuenta nueva.

### Cambio de responsables
- [ ] La persona encargada tiene su propia cuenta de Administrador y ya entró con ella.
- [ ] La cuenta de Administrador de quien entrega está desactivada.
- [ ] Se retiró a quien entrega de GitHub, AWS, Resend y el gestor de contraseñas, salvo acuerdo por escrito.

### Cierre de las cuentas anteriores
Solo con la aceptación firmada y pasado el plazo de resguardo que se acuerde:
- [ ] Borrar `entrega-datos/` del equipo y el prefijo `entrega/` de **ambos** buckets. Tienen versionado: las versiones anteriores tardan 30 días en eliminarse si no se borran a mano.
- [ ] Destruir el piloto anterior. El procedimiento «Destruir conservando datos» del [runbook](runbook-pilot.md#pausar-o-destruir) **deja un snapshot final**: bórralo también, junto con los snapshots manuales, para no conservar datos personales.
- [ ] Borrar en AWS `APP_KEY` y `MAIL_PASSWORD`, y revocar la clave anterior de Resend.
- [ ] Borrar los registros DNS del subdominio anterior.
- [ ] Eliminar la copia de `APP_KEY` de quien entrega, después de confirmar que la institución tiene la suya.
- [ ] Revisar la factura de AWS del mes siguiente: debe quedar en cero.

## 7. Acta de entrega

| Dato | Valor |
|---|---|
| Fecha | |
| Entrega (nombre y cargo) | |
| Recibe (nombre y cargo) | |
| Suplente | |
| Versión entregada (commit de `main`) | |
| Dirección web institucional | |
| ¿Incluye datos personales reales? (sí / no) | |
| Autorización del área jurídica (referencia) | |
| Plazo de resguardo del sitio anterior | |
| Fecha límite para borrar los datos anteriores | |

Quien recibe confirma:
- [ ] Acceso a GitHub, AWS, Resend, el DNS y el gestor de contraseñas.
- [ ] Recepción de `APP_KEY` por un medio seguro.
- [ ] Todas las comprobaciones de la parte 6.

Firmas: ______________________ (entrega)  ______________________ (recibe)
