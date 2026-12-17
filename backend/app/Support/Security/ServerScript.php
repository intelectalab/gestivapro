<?php

namespace App\Support\Security;

use App\Models\Project;
use App\Models\SecAsset;

/**
 * D-SRV-2 · Script para revisar un servidor desde dentro: corre Trivy (paquetes del sistema con CVE) y Lynis
 * (configuración y endurecimiento) en el propio servidor y sube los dos informes con el token del CI del proyecto.
 * El token no va escrito en el script: se pasa en GESTIVAPRO_TOKEN al correrlo. No se envían archivos del servidor,
 * solo los informes; Trivy busca vulnerabilidades (no claves ni configuración).
 */
class ServerScript
{
    public static function render(Project $project, SecAsset $asset): string
    {
        $api = rtrim((string) config('app.url'), '/').'/api/v1/escaneos';
        $name = preg_replace('/[^A-Za-z0-9._:\-\[\] ]/', '', (string) $asset->name) ?? '';

        return <<<BASH
#!/usr/bin/env bash
# GestivaPro · revisión del servidor desde dentro
# Proyecto {$project->key} · activo n.º {$asset->id} ({$name})
#
# Uso, como root:
#   GESTIVAPRO_TOKEN='tfc_…' bash gestivapro-servidor-{$asset->id}.sh
# El token es el del CI del proyecto (Seguridad › Conectar CI): solo sirve para enviar resultados.
#
# Necesita curl, Trivy (https://trivy.dev) y Lynis (apt install lynis · dnf install lynis).
# Solo envía los informes de Trivy y Lynis: ni claves, ni archivos del servidor.
set -euo pipefail

API='{$api}'
ASSET='{$asset->id}'

: "\${GESTIVAPRO_TOKEN:?Falta GESTIVAPRO_TOKEN: el token del CI del proyecto (Seguridad › Conectar CI).}"
if [ "\$(id -u)" -ne 0 ]; then
  echo 'Córrelo como root (con sudo) para revisar todo el sistema.' >&2
  exit 1
fi
command -v curl >/dev/null || { echo 'Falta curl.' >&2; exit 1; }

DIR="\$(mktemp -d)"
trap 'rm -rf "\$DIR"' EXIT
FILES=()

if command -v trivy >/dev/null; then
  echo 'Revisando los paquetes del sistema con Trivy…'
  if trivy rootfs --quiet --scanners vuln --format json --output "\$DIR/trivy.json" \
      --skip-dirs /proc --skip-dirs /sys --skip-dirs /dev --skip-dirs /run --skip-dirs /tmp --skip-dirs /var/lib/docker /; then
    FILES+=(-F "files[]=@\$DIR/trivy.json")
  else
    echo 'Aviso: Trivy no terminó; se envía solo lo de Lynis.' >&2
  fi
else
  echo 'Aviso: falta Trivy; se omite la revisión de paquetes. Cómo instalarlo: https://trivy.dev/latest/getting-started/installation/' >&2
fi

if command -v lynis >/dev/null; then
  echo 'Revisando la configuración con Lynis…'
  lynis audit system --quick --no-colors --quiet --report-file "\$DIR/lynis-report.dat" --logfile "\$DIR/lynis.log" >/dev/null 2>&1 || true
  if [ -s "\$DIR/lynis-report.dat" ]; then
    FILES+=(-F "files[]=@\$DIR/lynis-report.dat")
  fi
else
  echo 'Aviso: falta Lynis; se omite la revisión de la configuración (apt install lynis · dnf install lynis).' >&2
fi

if [ \${#FILES[@]} -eq 0 ]; then
  echo 'No hay nada que enviar: instala Trivy o Lynis.' >&2
  exit 1
fi

curl -fsS --max-time 300 -H "Authorization: Bearer \$GESTIVAPRO_TOKEN" -H 'Accept: application/json' -F "asset=\$ASSET" "\${FILES[@]}" "\$API"
echo
echo 'Listo: el resultado aparece en GestivaPro › Seguridad › Perfiles y escaneos en unos segundos.'

BASH;
    }
}
