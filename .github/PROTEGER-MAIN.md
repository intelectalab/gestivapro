# Proteger la rama main (S27 · QA-01)

El CI (`.github/workflows/calidad.yml`) corre solo en cada push y en cada pull request. Para que **nada entre a `main` sin el CI en verde**, hay que activar la protección en GitHub. Lo hace quien administra el repositorio, una sola vez.

**Requisito:** en un repositorio privado de una cuenta gratuita, GitHub no deja proteger ramas. Hace falta GitHub Pro o Team, o mover el repositorio a una organización.

## Pasos

1. Entra a GitHub › repositorio › **Settings › Branches › Add branch ruleset** (o «Add rule»).
2. Rama: `main`.
3. Marca:
   - **Require a pull request before merging**:
     - aprobaciones requeridas: **0** mientras el equipo sea una persona (decisión S27-2);
     - cuando haya equipo, sube a 1 y marca «Require review from Code Owners».
   - **Require status checks to pass**: busca y agrega **`calidad`**. Marca «Require branches to be up to date».
   - **Block force pushes**.
   - **Do not allow bypassing** (los administradores tampoco se saltan el CI).
4. Guarda.

## Cómo se trabaja después

```bash
git checkout -b s28-entregas
# ... cambios ...
git push -u origin s28-entregas
```

Luego abre el pull request en GitHub. Cuando `calidad` salga en verde, pulsa «Merge». El despliegue se sigue haciendo como siempre: después de fusionar, `deploy.sh` en el servidor.

## Qué revisa `calidad`

- **Backend:** todas las pruebas de PHPUnit sobre PostgreSQL 16, con los mismos usuarios de base que en producción (seguridad por filas incluida).
- **Pantallas:** tipos, revisión de código, Vitest y compilación.
- **Seguridad:**
  - **Opengrep** con las reglas propias: falla con severidad ERROR.
  - **Gitleaks** en todo el historial: solo avisa de claves nuevas, porque las de `.gitleaks-baseline.json` son datos de prueba ya revisados.
  - **Trivy** en las dependencias: falla con vulnerabilidades críticas o altas que tengan arreglo.

La prueba en el navegador (Playwright) corre en `main` y en los pull requests hacia `main`, pero no es obligatoria para fusionar: consume bastantes minutos de Actions.
