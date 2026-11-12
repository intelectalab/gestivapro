/**
 * Plantillas para que el CI del equipo escanee y envíe los resultados a GestivaPro (S4 · paso 1).
 * Todo va fijado por versión y huella SHA-256 (las mismas que el runner, runner/Dockerfile):
 * desde el ataque a Trivy de 2026 no se usan etiquetas «latest» ni acciones sin fijar por commit.
 */
const ENGINES = {
  opengrep: { url: 'https://github.com/opengrep/opengrep/releases/download/v1.31.0/opengrep_manylinux_x86', file: 'opengrep', sha: 'dbbe3c2058dbe600c449a8ba22ea79a1643a6660658400090d0323a8d0d31147' },
  gitleaks: { url: 'https://github.com/gitleaks/gitleaks/releases/download/v8.30.1/gitleaks_8.30.1_linux_x64.tar.gz', file: 'gitleaks.tgz', sha: '551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb' },
  trivy: { url: 'https://github.com/aquasecurity/trivy/releases/download/v0.76.0/trivy_0.76.0_Linux-64bit.tar.gz', file: 'trivy.tgz', sha: 'e24b1c51293c1b15e4ba8d45bbc7891ba053f90278ec2698f3562c993e145fe7' },
  syft: { url: 'https://github.com/anchore/syft/releases/download/v1.54.1/syft_1.54.1_linux_amd64.tar.gz', file: 'syft.tgz', sha: 'c069905b391cc4c20a5ba65ad5c10be2a7ba074f8ea6ad203e24d14e303dad47' },
}

const CHECKOUT = 'actions/checkout@11bd71901bbe5b1630ceea73d27597364c9af683 # v4.2.2'

function install(indent: string): string {
  // Los motores van a /tmp/tfa (fuera del repositorio), para no escanearlos junto con el código.
  const lines = ['set -eu', 'mkdir -p /tmp/tfa/out && cd /tmp/tfa']
  for (const e of Object.values(ENGINES)) {
    lines.push(`curl -fsSLo ${e.file} ${e.url}`)
    lines.push(`echo "${e.sha}  ${e.file}" | sha256sum -c -`)
  }
  lines.push('chmod +x opengrep && tar -xzf gitleaks.tgz gitleaks && tar -xzf trivy.tgz trivy && tar -xzf syft.tgz syft && cd -')
  return lines.map((l) => indent + l).join('\n')
}

/**
 * S25 (SEC-17): lo que se envía sale de SCAN_COMMIT, SCAN_BRANCH, SCAN_PR y SCAN_SOURCE, que cada CI llena.
 * En un pull request va el commit real del PR (no el de fusión temporal), su número y la rama de origen:
 * así GestivaPro lo compara con la rama principal sin cerrar ni reabrir sus hallazgos.
 */
function scan(indent: string, project: string): string {
  return [
    'export LANG=C.UTF-8 LC_ALL=C.UTF-8 PYTHONUTF8=1  # las reglas llevan tildes',
    'curl -fsS -H "Authorization: Bearer $GESTIVAPRO_TOKEN" "$GESTIVAPRO_URL/api/v1/reglas" -o /tmp/tfa/gestivapro-owasp.yml',
    '/tmp/tfa/opengrep scan --config /tmp/tfa/gestivapro-owasp.yml --sarif --output /tmp/tfa/out/opengrep.sarif . || true',
    '/tmp/tfa/gitleaks git . --redact --no-banner --exit-code 0 --report-format sarif --report-path /tmp/tfa/out/gitleaks.sarif || true',
    '/tmp/tfa/trivy fs --scanners vuln,misconfig,secret --skip-version-check --format json --output /tmp/tfa/out/trivy.json --exit-code 0 . || true',
    '/tmp/tfa/syft dir:. -q -o cyclonedx-json=/tmp/tfa/out/sbom.cdx.json || true',
    '# Se envían los archivos que cada motor haya dejado (si uno falla, llegan los demás).',
    'set --; for f in /tmp/tfa/out/*; do [ -s "$f" ] && set -- "$@" -F "files[]=@$f"; done',
    '[ -n "${SCAN_PR:-}" ] && set -- "$@" -F "pr=$SCAN_PR" -F "source_branch=${SCAN_SOURCE:-}"',
    `curl -fsS -X POST "$GESTIVAPRO_URL/api/v1/escaneos" -H "Authorization: Bearer $GESTIVAPRO_TOKEN" \\`,
    `  -F project=${project} -F "commit=$SCAN_COMMIT" -F "branch=$SCAN_BRANCH" "$@"`,
    '# S29: si las pruebas del CI dejan un JUnit (junit.xml o el de GESTIVAPRO_JUNIT), se envía al expediente.',
    'J="${GESTIVAPRO_JUNIT:-junit.xml}"; if [ -s "$J" ]; then',
    '  curl -fsS -X POST "$GESTIVAPRO_URL/api/v1/pruebas" -H "Authorization: Bearer $GESTIVAPRO_TOKEN" -F "commit=$SCAN_COMMIT" -F "branch=$SCAN_BRANCH" \\',
    '    ${SCAN_PR:+-F "pr=$SCAN_PR" -F "source_branch=$SCAN_SOURCE"} -F suite=ci -F "file=@$J"',
    'fi',
  ].map((l) => indent + l).join('\n')
}

/**
 * S28 (ENT-02 · compuerta en el repositorio del cliente): paso opcional que pregunta a GestivaPro si el commit puede
 * fusionarse. Espera hasta 3 minutos a que se procese el escaneo; falla si la compuerta no está en «pass».
 * Se activa con la variable GESTIVAPRO_GATE=true; para que impida fusionar, márcalo como verificación obligatoria.
 */
function gate(indent: string, project: string): string {
  return [
    `# Compuerta del expediente de entrega del proyecto ${project}`,
    'for i in 1 2 3 4 5 6 7 8 9; do',
    '  r=$(curl -fsS -H "Authorization: Bearer $GESTIVAPRO_TOKEN" "$GESTIVAPRO_URL/api/v1/compuerta?commit=$SCAN_COMMIT&pr=$SCAN_PR" | grep -o \'"result":"[a-z]*"\' | cut -d\'"\' -f4)',
    '  echo "Compuerta GestivaPro: ${r:-sin respuesta}"',
    '  [ "$r" = pass ] && exit 0',
    '  [ "$r" = fail ] && { echo "Hay controles que fallan: revisa el expediente en GestivaPro."; exit 1; }',
    '  sleep 20',
    'done',
    'echo "La compuerta sigue pendiente (falta un control o la aprobación). Vuelve a correr este paso cuando esté aprobado."; exit 1',
  ].map((l) => indent + l).join('\n')
}

/**
 * S34b (ARQ-01, DT-20): paso opcional que compara el OpenAPI de la rama base con el del PR usando oasdiff v1.37.0
 * (Apache-2.0, imagen fijada por su huella) y envía los cambios a GestivaPro (control «Contrato de la API»).
 * Se activa con la variable GESTIVAPRO_OPENAPI con la ruta del archivo (por ejemplo docs/openapi.yaml).
 */
const OASDIFF = 'tufin/oasdiff:v1.37.0@sha256:ff02af37a254b5199b9d72e7bba93dae5837a9119d59459168d1398893b47aea'

function contract(indent: string): string {
  return [
    'git show "origin/$BASE_REF:$GESTIVAPRO_OPENAPI" > /tmp/openapi-base.yaml 2>/dev/null || { echo "La rama base no tiene $GESTIVAPRO_OPENAPI: no hay contra qué comparar."; exit 0; }',
    'cp "$GESTIVAPRO_OPENAPI" /tmp/openapi-pr.yaml',
    `docker run --rm -v /tmp:/tmp ${OASDIFF} changelog /tmp/openapi-base.yaml /tmp/openapi-pr.yaml --format json > /tmp/oasdiff.json`,
    'curl -fsS -X POST "$GESTIVAPRO_URL/api/v1/contrato" -H "Authorization: Bearer $GESTIVAPRO_TOKEN" -F "commit=$SCAN_COMMIT" -F "pr=$SCAN_PR" -F "file=@/tmp/oasdiff.json"',
  ].map((l) => indent + l).join('\n')
}

export function githubActions(project: string): string {
  return `name: GestivaPro
on: [push, pull_request]
permissions:
  contents: read
jobs:
  escaneo:
    runs-on: ubuntu-24.04
    steps:
      - uses: ${CHECKOUT}
        with:
          fetch-depth: 0
          # En un pull request se escanea el commit real del PR, no el de fusión temporal.
          ref: \${{ github.event.pull_request.head.sha || github.sha }}
      - name: Instalar motores (versiones fijas, comprobadas por huella)
        run: |
${install('          ')}
      - name: Escanear y enviar los resultados a GestivaPro
        env:
          GESTIVAPRO_URL: \${{ secrets.GESTIVAPRO_URL }}
          GESTIVAPRO_TOKEN: \${{ secrets.GESTIVAPRO_TOKEN }}
          SCAN_COMMIT: \${{ github.event.pull_request.head.sha || github.sha }}
          SCAN_BRANCH: \${{ github.base_ref || github.ref_name }}
          SCAN_PR: \${{ github.event.pull_request.number }}
          SCAN_SOURCE: \${{ github.head_ref }}
        run: |
${scan('          ', project)}
      - name: Contrato de la API (opcional)
        # Se activa con la variable GESTIVAPRO_OPENAPI (ruta del OpenAPI en el repositorio); solo en pull requests.
        if: \${{ vars.GESTIVAPRO_OPENAPI != '' && github.event_name == 'pull_request' }}
        env:
          GESTIVAPRO_URL: \${{ secrets.GESTIVAPRO_URL }}
          GESTIVAPRO_TOKEN: \${{ secrets.GESTIVAPRO_TOKEN }}
          GESTIVAPRO_OPENAPI: \${{ vars.GESTIVAPRO_OPENAPI }}
          BASE_REF: \${{ github.base_ref }}
          SCAN_COMMIT: \${{ github.event.pull_request.head.sha }}
          SCAN_PR: \${{ github.event.pull_request.number }}
        run: |
${contract('          ')}
      - name: Compuerta GestivaPro (opcional)
        # Se activa con la variable del repositorio GESTIVAPRO_GATE=true; solo en pull requests.
        if: \${{ vars.GESTIVAPRO_GATE == 'true' && github.event_name == 'pull_request' }}
        env:
          GESTIVAPRO_URL: \${{ secrets.GESTIVAPRO_URL }}
          GESTIVAPRO_TOKEN: \${{ secrets.GESTIVAPRO_TOKEN }}
          SCAN_COMMIT: \${{ github.event.pull_request.head.sha }}
          SCAN_PR: \${{ github.event.pull_request.number }}
        run: |
${gate('          ', project)}
`
}

export function gitlabCi(project: string): string {
  return `gestivapro:
  stage: test
  image: debian:bookworm-slim
  variables:
    GIT_DEPTH: "0"
  before_script:
    - apt-get update -qq && apt-get install -y -qq curl ca-certificates git >/dev/null
  script:
    - |
${install('      ')}
    - |
      # En un merge request se envía el commit de la rama de origen, su número y las dos ramas.
      SCAN_COMMIT="\${CI_MERGE_REQUEST_SOURCE_BRANCH_SHA:-$CI_COMMIT_SHA}"
      SCAN_BRANCH="\${CI_MERGE_REQUEST_TARGET_BRANCH_NAME:-$CI_COMMIT_REF_NAME}"
      SCAN_PR="\${CI_MERGE_REQUEST_IID:-}"
      SCAN_SOURCE="\${CI_MERGE_REQUEST_SOURCE_BRANCH_NAME:-}"
${scan('      ', project)}

# Compuerta GestivaPro (opcional): se activa con la variable GESTIVAPRO_GATE=true, solo en merge requests.
gestivapro-compuerta:
  stage: test
  needs: [gestivapro]
  image: debian:bookworm-slim
  rules:
    - if: '$GESTIVAPRO_GATE == "true" && $CI_MERGE_REQUEST_IID'
  before_script:
    - apt-get update -qq && apt-get install -y -qq curl ca-certificates >/dev/null
  script:
    - |
      SCAN_COMMIT="\${CI_MERGE_REQUEST_SOURCE_BRANCH_SHA:-$CI_COMMIT_SHA}"
      SCAN_PR="$CI_MERGE_REQUEST_IID"
${gate('      ', project)}
`
}
