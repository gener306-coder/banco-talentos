# Afinaciones posteriores al cierre

El proyecto se cerró con 20 Sprints ([Sprint 20](sprint-20.md)). Este archivo registra ajustes leves y transversales aprobados por el responsable después del cierre. No abre un Sprint nuevo ni autoriza funcionalidades.

## AF-01 — Fechas estáticas en la conversación

**Fecha:** 27 de diciembre de 2026.

- **Problema:** la fecha de cada día se fijaba bajo el encabezado del chat al desplazar el hilo y en ocasiones tapaba mensajes.
- **Cambio:** la fecha («Hoy», «Ayer», «12 nov») aparece una sola vez, centrada antes del primer mensaje de su día, y se desplaza con el hilo.
- **Sustituye:** el separador fijo y su desvanecido de T-S13-07 (CA-18 del [Sprint 13](sprint-13.md)).
- **Archivos:** `frontend/src/linkage/LinkageConversation.tsx`, `linkage.css` y `LinkageConversation.test.tsx`. Sin cambios en la API ni en los datos.
- **Verificación:** la prueba «cada día muestra su fecha una sola vez, antes de sus mensajes, y no cambia al desplazar el hilo», más una revisión en navegador en escritorio y a 390 px, con tema claro y oscuro.
