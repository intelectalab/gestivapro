# GestivaPro

*Proyectos de software seguros y auditados.* (Antes se llamó TaskFlow Audit y luego Sello de Software; las carpetas, la base y los comandos `tfa:` conservan ese nombre interno.)

Gestor de proyectos de software con control de calidad y seguridad: ninguna versión pasa a Producción sin cumplir el «Estándar mínimo de entrega» (21 puntos). Tiene tres formas de uso: interno en GSC, SaaS para clientes e instalación dedicada para gobierno.

| Carpeta | Contenido |
|---|---|
| `backend/` | API en Laravel 13 sobre PostgreSQL |
| `frontend/` | Aplicación web en React, TypeScript y Vite |
| `docker/`, `docker-compose.yml` | Base de datos y correo de pruebas para desarrollo |
| `runner/` | Runner de escaneo (Docker): Opengrep, Gitleaks, Trivy y Syft; y otro con ZAP |

Este repositorio lleva solo código. La documentación (instalación, avances, pendientes, manual por rol) y el prototipo de referencia se entregan aparte.
