"""
Runner de TaskFlow Audit: pide trabajos de escaneo a la API, corre los motores y envía los resultados.

- No toca la base de datos: solo habla con TaskFlow por HTTPS con su token (TFA_RUNNER_TOKEN).
- El token de GitHub de un trabajo se usa solo para clonar (en una cabecera, nunca en la URL ni en el
  registro) y se olvida al terminar.
- Cada trabajo corre en una carpeta temporal que se borra al final.

Variables: TFA_URL (por ejemplo https://tf.empresa.pe), TFA_RUNNER_TOKEN, TFA_RUNNER_KIND (codigo | dast),
TFA_POLL_SECONDS (por defecto 15).
"""

import base64
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid
import zipfile

VERSION = "1.0.0"
URL = os.environ.get("TFA_URL", "").rstrip("/")
TOKEN = os.environ.get("TFA_RUNNER_TOKEN", "")
KIND = os.environ.get("TFA_RUNNER_KIND", "codigo")
POLL = int(os.environ.get("TFA_POLL_SECONDS", "15"))
MAX_ZIP_BYTES = 200 * 1024 * 1024  # al descomprimir


def api(method, path, body=None, headers=None, raw=False, timeout=60):
    data = None
    hdrs = {"Authorization": f"Bearer {TOKEN}", "Accept": "application/json", "X-Runner-Version": VERSION}
    if body is not None:
        data = json.dumps(body).encode()
        hdrs["Content-Type"] = "application/json"
    hdrs.update(headers or {})
    req = urllib.request.Request(URL + "/api" + path, data=data, headers=hdrs, method=method)
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        content = resp.read()
        if raw:
            return resp.status, content
        return resp.status, (json.loads(content) if content else None)


def send_files(job_id, status, files, error=None, commit=None):
    """Envía los resultados en multipart/form-data (sin librerías externas)."""
    boundary = uuid.uuid4().hex
    parts = []

    def field(name, value):
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())

    field("status", status)
    if error:
        field("error", error[:390])
    if commit:
        field("commit", commit)
    for path in files:
        name = os.path.basename(path)
        with open(path, "rb") as fh:
            content = fh.read()
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\nContent-Type: application/json\r\n\r\n'.encode() + content + b"\r\n")
    parts.append(f"--{boundary}--\r\n".encode())
    req = urllib.request.Request(URL + f"/api/runner/trabajos/{job_id}/resultados", data=b"".join(parts), method="POST", headers={
        "Authorization": f"Bearer {TOKEN}", "Accept": "application/json", "X-Runner-Version": VERSION,
        "Content-Type": f"multipart/form-data; boundary={boundary}"})
    with urllib.request.urlopen(req, timeout=300) as resp:
        return resp.status


class Job:
    def __init__(self, data):
        self.id = data["id"]
        self.engines = data["engines"]
        self.timeout = int(data["timeout_min"]) * 60
        self.source = data["source"]
        self.started = time.time()
        self.lines = []

    def log(self, line):
        print(f"[trabajo {self.id}] {line}", flush=True)
        self.lines.append(line)
        if len(self.lines) >= 5:
            self.flush()

    def flush(self):
        if self.lines:
            try:
                api("POST", f"/runner/trabajos/{self.id}/registro", {"lines": self.lines[:50]})
            except Exception:  # la bitácora no debe detener el escaneo
                pass
            self.lines = []

    def remaining(self):
        return max(30, self.timeout - int(time.time() - self.started))


def run(cmd, job, cwd, env=None, ok_codes=(0,)):
    """Corre un comando con el tiempo que le queda al trabajo. Devuelve True si terminó bien."""
    try:
        proc = subprocess.run(cmd, cwd=cwd, env={**os.environ, **(env or {})}, capture_output=True, text=True, timeout=job.remaining())
    except subprocess.TimeoutExpired:
        job.log(f"{cmd[0]}: tiempo máximo excedido")
        return False
    if proc.returncode not in ok_codes:
        tail = (proc.stderr or proc.stdout or "").strip().splitlines()[-3:]
        job.log(f"{cmd[0]} terminó con código {proc.returncode}: {' | '.join(tail)[:300]}")
        return False
    return True


def safe_extract(zip_path, dest):
    """Descomprime sin dejar que un archivo escape de la carpeta (zip slip) ni pase del tamaño máximo."""
    total = 0
    with zipfile.ZipFile(zip_path) as zf:
        for info in zf.infolist():
            target = os.path.realpath(os.path.join(dest, info.filename))
            if not target.startswith(os.path.realpath(dest) + os.sep):
                raise ValueError(f"ruta no permitida en el ZIP: {info.filename}")
            total += info.file_size
            if total > MAX_ZIP_BYTES:
                raise ValueError("el ZIP descomprimido pasa de 200 MB")
        zf.extractall(dest)


def prepare(job, work, config):
    src = job.source
    target = os.path.join(work, "src")
    if src["type"] == "git":
        args = ["git", "-c", "credential.helper=", "-c", "core.askPass=true"]
        if src.get("token"):
            basic = base64.b64encode(f"x-access-token:{src['token']}".encode()).decode()
            args += ["-c", f"http.extraHeader=Authorization: Basic {basic}"]
        args += ["clone", "--depth", "1", "--quiet"]
        if src.get("branch"):
            args += ["--branch", src["branch"]]
        args += [src["url"], target]
        job.log("Clonando el repositorio" + (f" (rama {src['branch']})" if src.get("branch") else ""))
        if not run(args, job, work, env={"GIT_TERMINAL_PROMPT": "0"}):
            raise RuntimeError("no se pudo clonar el repositorio (¿privado y sin token en Código › Conexión?)")
        src["token"] = None  # ya no hace falta
        commit = subprocess.run(["git", "rev-parse", "HEAD"], cwd=target, capture_output=True, text=True).stdout.strip()
        job.log(f"Repositorio clonado ({commit[:7]})")
        return target, commit
    if src["type"] == "zip":
        status, content = api("GET", src["download"].replace("/api", "", 1), raw=True, timeout=300)
        if hashlib.sha256(content).hexdigest() != src.get("sha256"):
            raise RuntimeError("el ZIP descargado no coincide con su huella")
        zpath = os.path.join(work, "activo.zip")
        with open(zpath, "wb") as fh:
            fh.write(content)
        os.makedirs(target)
        safe_extract(zpath, target)
        job.log("ZIP descargado y descomprimido")
        return target, None
    return None, None


def produced(path, job, engine):
    """Un motor solo cuenta si dejó su archivo de resultados."""
    if os.path.exists(path) and os.path.getsize(path) > 0:
        job.log(f"{engine}: listo")
        return True
    job.log(f"{engine}: no dejó resultados")
    return False


def scan_code(job, work, target, config):
    out = os.path.join(work, "out")
    os.makedirs(out)
    os.makedirs("/tmp/.opengrep", exist_ok=True)
    files = []
    offline = config.get("offline")
    if "opengrep" in job.engines and target:
        # Las reglas se piden a TaskFlow en cada trabajo (son propias: ver D-07).
        _, rules = api("GET", "/runner/reglas", raw=True)
        rules_path = os.path.join(work, "taskflow-owasp.yml")
        with open(rules_path, "wb") as fh:
            fh.write(rules)
        if run(["opengrep", "scan", "--config", rules_path, "--sarif", "--output", f"{out}/opengrep.sarif", "--quiet", "--disable-version-check", "."], job, target, ok_codes=(0, 1)):
            if produced(f"{out}/opengrep.sarif", job, "opengrep"):
                files.append(f"{out}/opengrep.sarif")
    if "gitleaks" in job.engines and target:
        mode = "git" if os.path.isdir(os.path.join(target, ".git")) else "dir"
        if run(["gitleaks", mode, ".", "--redact", "--no-banner", "--exit-code", "0", "--report-format", "sarif", "--report-path", f"{out}/gitleaks.sarif"], job, target):
            if produced(f"{out}/gitleaks.sarif", job, "gitleaks"):
                files.append(f"{out}/gitleaks.sarif")
    if "trivy" in job.engines:
        flags = ["--format", "json", "--output", f"{out}/trivy.json", "--exit-code", "0", "--quiet"]
        if offline or not config.get("trivy_db"):
            flags += ["--skip-db-update", "--offline-scan"]
        cmd = ["trivy", "image", *flags, job.source["image"]] if job.source["type"] == "image" else ["trivy", "fs", "--scanners", "vuln,misconfig,secret", *flags, "."]
        if run(cmd, job, target or work):
            if produced(f"{out}/trivy.json", job, "trivy"):
                files.append(f"{out}/trivy.json")
    if "syft" in job.engines:
        subject = job.source["image"] if job.source["type"] == "image" else "dir:."
        if run(["syft", subject, "-q", "-o", f"cyclonedx-json={out}/sbom.cdx.json"], job, target or work):
            if produced(f"{out}/sbom.cdx.json", job, "syft"):
                files.append(f"{out}/sbom.cdx.json")
    return files


def scan_web(job, work):
    out = os.path.join(work, "out")
    os.makedirs(out, mode=0o777)
    os.chmod(out, 0o777)
    script = "zap-full-scan.py" if job.source.get("zap_mode") == "activo" else "zap-baseline.py"
    job.log(f"ZAP {'activo' if script == 'zap-full-scan.py' else 'pasivo'} sobre {job.source['url']}")
    # Códigos de ZAP: 0 sin alertas, 1/2 con alertas; ambos son un escaneo correcto.
    run([script, "-t", job.source["url"], "-J", "zap.json", "-I"], job, "/zap/wrk", ok_codes=(0, 1, 2))
    path = "/zap/wrk/zap.json"
    if os.path.exists(path):
        shutil.move(path, f"{out}/zap.json")
        job.log("zap: listo")
        return [f"{out}/zap.json"]
    return []


def handle(data, config):
    job = Job(data)
    work = tempfile.mkdtemp(prefix=f"tfa-{job.id}-")
    try:
        if KIND == "dast":
            files, commit = scan_web(job, work), None
        else:
            target, commit = prepare(job, work, config)
            files = scan_code(job, work, target, config)
        job.flush()
        status = "ok" if files else "fallo"
        send_files(job.id, status, files, error=None if files else "ningún motor produjo resultados", commit=commit)
        print(f"[trabajo {job.id}] enviado ({len(files)} archivos)", flush=True)
    except Exception as exc:  # cualquier error se informa y el runner sigue
        job.log(f"Error: {exc}")
        job.flush()
        try:
            send_files(job.id, "fallo", [], error=str(exc))
        except Exception:
            pass
    finally:
        shutil.rmtree(work, ignore_errors=True)


def main():
    if not URL or not TOKEN.startswith("tfr_"):
        print("Falta TFA_URL o TFA_RUNNER_TOKEN.", file=sys.stderr)
        sys.exit(2)
    print(f"Runner {KIND} {VERSION} conectado a {URL}", flush=True)
    while True:
        try:
            _, config = api("GET", "/runner/configuracion")
            status, payload = api("POST", "/runner/trabajo")
            if status == 200 and payload:
                handle(payload["data"], config["data"])
                continue
        except urllib.error.HTTPError as exc:
            if exc.code == 401:
                print("El token del runner no es válido o fue revocado.", file=sys.stderr)
                sys.exit(3)
            print(f"La API respondió {exc.code}; reintento.", file=sys.stderr, flush=True)
        except (urllib.error.URLError, TimeoutError) as exc:
            print(f"Sin conexión con TaskFlow ({exc}); reintento.", file=sys.stderr, flush=True)
        time.sleep(POLL)


if __name__ == "__main__":
    main()
