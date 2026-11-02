# Runner de código de Sello de Software: Opengrep (con las reglas propias que entrega Sello de Software), Gitleaks, Trivy y Syft.
# Cada motor se descarga en una versión fija y se comprueba con su huella SHA-256 oficial
# (desde el ataque a Trivy de 2026 nunca se usan etiquetas «latest» ni versiones sin huella).
FROM python:3.12-slim-bookworm@sha256:e697c81897302a4c4333bade000d98038fbb21eb064f8ee1fd42d02ebcd9d337

ARG OPENGREP_VERSION=v1.31.0
ARG OPENGREP_SHA256=dbbe3c2058dbe600c449a8ba22ea79a1643a6660658400090d0323a8d0d31147
ARG GITLEAKS_VERSION=8.30.1
ARG GITLEAKS_SHA256=551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb
ARG TRIVY_VERSION=0.76.0
ARG TRIVY_SHA256=e24b1c51293c1b15e4ba8d45bbc7891ba053f90278ec2698f3562c993e145fe7
ARG SYFT_VERSION=1.54.1
ARG SYFT_SHA256=c069905b391cc4c20a5ba65ad5c10be2a7ba074f8ea6ad203e24d14e303dad47

RUN apt-get update \
 && apt-get install -y --no-install-recommends git ca-certificates curl \
 && rm -rf /var/lib/apt/lists/*

RUN set -eux; cd /tmp; \
    curl -fsSLo opengrep "https://github.com/opengrep/opengrep/releases/download/${OPENGREP_VERSION}/opengrep_manylinux_x86"; \
    echo "${OPENGREP_SHA256}  opengrep" | sha256sum -c -; install -m 0755 opengrep /usr/local/bin/opengrep; \
    curl -fsSLo gitleaks.tgz "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/gitleaks_${GITLEAKS_VERSION}_linux_x64.tar.gz"; \
    echo "${GITLEAKS_SHA256}  gitleaks.tgz" | sha256sum -c -; tar -xzf gitleaks.tgz gitleaks; install -m 0755 gitleaks /usr/local/bin/gitleaks; \
    curl -fsSLo trivy.tgz "https://github.com/aquasecurity/trivy/releases/download/v${TRIVY_VERSION}/trivy_${TRIVY_VERSION}_Linux-64bit.tar.gz"; \
    echo "${TRIVY_SHA256}  trivy.tgz" | sha256sum -c -; tar -xzf trivy.tgz trivy; install -m 0755 trivy /usr/local/bin/trivy; \
    curl -fsSLo syft.tgz "https://github.com/anchore/syft/releases/download/v${SYFT_VERSION}/syft_${SYFT_VERSION}_linux_amd64.tar.gz"; \
    echo "${SYFT_SHA256}  syft.tgz" | sha256sum -c -; tar -xzf syft.tgz syft; install -m 0755 syft /usr/local/bin/syft; \
    rm -f /tmp/*

COPY agent.py /opt/taskflow/agent.py

# Sin privilegios: el runner no necesita ser root.
RUN useradd --create-home --uid 10001 runner && mkdir -p /home/runner/.cache/trivy && chown -R runner /home/runner
USER runner
# Opengrep se desempaca la primera vez en ~/.cache: se hace aquí, porque en marcha el disco es de solo lectura.
# Su bitácora (~/.opengrep) va a /tmp, que sí se puede escribir.
RUN opengrep --version && rm -rf /home/runner/.opengrep && ln -s /tmp/.opengrep /home/runner/.opengrep
# Las reglas llevan tildes: Opengrep debe leerlas en UTF-8.
ENV TFA_RUNNER_KIND=codigo TRIVY_CACHE_DIR=/home/runner/.cache/trivy LANG=C.UTF-8 LC_ALL=C.UTF-8 PYTHONUTF8=1
ENTRYPOINT ["python", "-u", "/opt/taskflow/agent.py"]
