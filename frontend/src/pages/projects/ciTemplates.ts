/**
 * Plantillas para que el CI del equipo escanee y envíe los resultados a Sello de Software (S4 · paso 1).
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

function scan(indent: string, project: string, commitVar: string, branchVar: string): string {
  return [
    'export LANG=C.UTF-8 LC_ALL=C.UTF-8 PYTHONUTF8=1  # las reglas llevan tildes',
    'curl -fsS -H "Authorization: Bearer $TASKFLOW_TOKEN" "$TASKFLOW_URL/api/v1/reglas" -o /tmp/tfa/taskflow-owasp.yml',
    '/tmp/tfa/opengrep scan --config /tmp/tfa/taskflow-owasp.yml --sarif --output /tmp/tfa/out/opengrep.sarif . || true',
    '/tmp/tfa/gitleaks git . --redact --no-banner --exit-code 0 --report-format sarif --report-path /tmp/tfa/out/gitleaks.sarif || true',
    '/tmp/tfa/trivy fs --scanners vuln,misconfig,secret --skip-version-check --format json --output /tmp/tfa/out/trivy.json --exit-code 0 . || true',
    '/tmp/tfa/syft dir:. -q -o cyclonedx-json=/tmp/tfa/out/sbom.cdx.json || true',
    '# Se envían los archivos que cada motor haya dejado (si uno falla, llegan los demás).',
    'set --; for f in /tmp/tfa/out/*; do [ -s "$f" ] && set -- "$@" -F "files[]=@$f"; done',
    `curl -fsS -X POST "$TASKFLOW_URL/api/v1/escaneos" -H "Authorization: Bearer $TASKFLOW_TOKEN" \\`,
    `  -F project=${project} -F commit=${commitVar} -F branch=${branchVar} "$@"`,
  ].map((l) => indent + l).join('\n')
}

export function githubActions(project: string): string {
  return `name: Sello de Software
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
      - name: Instalar motores (versiones fijas, comprobadas por huella)
        run: |
${install('          ')}
      - name: Escanear y enviar los resultados a Sello de Software
        env:
          TASKFLOW_URL: \${{ secrets.TASKFLOW_URL }}
          TASKFLOW_TOKEN: \${{ secrets.TASKFLOW_TOKEN }}
        run: |
${scan('          ', project, '$GITHUB_SHA', '$GITHUB_REF_NAME')}
`
}

export function gitlabCi(project: string): string {
  return `taskflow-audit:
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
${scan('      ', project, '$CI_COMMIT_SHA', '$CI_COMMIT_REF_NAME')}
`
}
