"""
Runner de GestivaPro: pide trabajos de escaneo a la API, corre los motores y envía los resultados.

- No toca la base de datos: solo habla con GestivaPro por HTTPS con su token (TFA_RUNNER_TOKEN).
- El token de GitHub de un trabajo se usa solo para clonar (en una cabecera, nunca en la URL ni en el
  registro) y se olvida al terminar.
- Cada trabajo corre en una carpeta temporal que se borra al final.

Variables: TFA_URL (por ejemplo https://tf.empresa.pe), TFA_RUNNER_TOKEN, TFA_RUNNER_KIND (codigo | dast | nube),
TFA_POLL_SECONDS (por defecto 15). Para apps móviles (S13): MOBSF_URL y MOBSF_API_KEY del contenedor de MobSF.

S13: el runner DAST también prueba API con su definición OpenAPI; el de código, apps APK/IPA con MobSF
(el archivo se borra de MobSF al terminar); el de nube corre Prowler con credenciales de solo lectura
(en AWS comprueba antes que no puedan escribir).
"""

import base64
import ipaddress
import hashlib
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile

VERSION = "1.0.0"
URL = os.environ.get("TFA_URL", "").rstrip("/")
TOKEN = os.environ.get("TFA_RUNNER_TOKEN", "")
KIND = os.environ.get("TFA_RUNNER_KIND", "codigo")
POLL = int(os.environ.get("TFA_POLL_SECONDS", "15"))
MAX_ZIP_BYTES = 200 * 1024 * 1024  # al descomprimir
MOBSF_URL = os.environ.get("MOBSF_URL", "http://mobsf:8000").rstrip("/")
MOBSF_KEY = os.environ.get("MOBSF_API_KEY", "")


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


MAX_ZIP_FILES = 20000


def public_target(url):
    """S25 (SEC-16): None si la dirección resuelve solo a IP públicas; si no, el motivo.
    Se revisa justo antes de ZAP, por si el nombre cambió de IP después de ponerlo en cola."""
    host = (urllib.parse.urlsplit(url).hostname or "").strip("[]")
    if not host:
        return "la dirección no tiene nombre de servidor"
    try:
        infos = socket.getaddrinfo(host, None)
    except socket.gaierror:
        return f"no se encontró la dirección de {host}"
    for info in infos:
        ip = ipaddress.ip_address(info[4][0].split("%")[0])
        if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
            ip = ip.ipv4_mapped
        # is_global descarta redes privadas, la propia máquina, enlace local (metadata de la nube) y CGNAT.
        if not ip.is_global or ip in ipaddress.ip_network("100.64.0.0/10"):
            return f"{host} apunta a una dirección interna ({ip}): no se escanea"
    return None


def safe_extract(zip_path, dest):
    """Descomprime sin dejar que un archivo escape de la carpeta (zip slip) ni pase del tamaño
    ni de la cantidad de archivos máximos (S25: 20 000)."""
    total = 0
    with zipfile.ZipFile(zip_path) as zf:
        if len(zf.infolist()) > MAX_ZIP_FILES:
            raise ValueError(f"el ZIP tiene más de {MAX_ZIP_FILES} archivos")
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
        # S25 (SEC-03): solo https, y la dirección va después de «--» para que no se lea como opción.
        if not str(src.get("url", "")).startswith("https://"):
            raise RuntimeError("solo se clonan repositorios por https")
        args = ["git", "-c", "credential.helper=", "-c", "core.askPass=true", "-c", "protocol.allow=never", "-c", "protocol.https.allow=always"]
        if src.get("token"):
            basic = base64.b64encode(f"x-access-token:{src['token']}".encode()).decode()
            args += ["-c", f"http.extraHeader=Authorization: Basic {basic}"]
        # Historial completo (no solo el último commit): Gitleaks busca claves en todos los commits.
        args += ["clone", "--quiet", "--no-tags"]
        if src.get("branch"):
            args += ["--branch", src["branch"]]
        args += ["--", src["url"], target]
        job.log("Clonando el repositorio con su historial" + (f" (rama {src['branch']})" if src.get("branch") else ""))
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
        # Las reglas se piden a GestivaPro en cada trabajo (son propias: ver D-07).
        _, rules = api("GET", "/runner/reglas", raw=True)
        rules_path = os.path.join(work, "taskflow-owasp.yml")
        with open(rules_path, "wb") as fh:
            fh.write(rules)
        if run(["opengrep", "scan", "--config", rules_path, "--sarif", "--output", f"{out}/opengrep.sarif", "--quiet", "--disable-version-check", "."], job, target, ok_codes=(0, 1)):
            if produced(f"{out}/opengrep.sarif", job, "opengrep"):
                files.append(f"{out}/opengrep.sarif")
        # S13-4: datos personales, aparte y también en carpetas de pruebas y registros (las reglas de código las ignoran).
        _, pii = api("GET", "/runner/reglas?conjunto=datos", raw=True)
        pii_path = os.path.join(work, "taskflow-datos.yml")
        with open(pii_path, "wb") as fh:
            fh.write(pii)
        ignore = os.path.join(target, ".semgrepignore")
        saved = open(ignore, "rb").read() if os.path.exists(ignore) else None
        with open(ignore, "w") as fh:
            fh.write("node_modules/\nvendor/\n.git/\n")
        try:
            if run(["opengrep", "scan", "--config", pii_path, "--sarif", "--output", f"{out}/datos.sarif", "--quiet", "--disable-version-check", "."], job, target, ok_codes=(0, 1)):
                if produced(f"{out}/datos.sarif", job, "datos personales"):
                    files.append(f"{out}/datos.sarif")
        finally:
            if saved is None:
                os.remove(ignore)
            else:
                with open(ignore, "wb") as fh:
                    fh.write(saved)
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
    problem = public_target(job.source["url"])
    if problem:
        raise RuntimeError(problem)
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


def download(job, work, name):
    _, content = api("GET", job.source.get("download", job.source.get("spec", "")).replace("/api", "", 1), raw=True, timeout=600)
    if job.source.get("sha256") and hashlib.sha256(content).hexdigest() != job.source["sha256"]:
        raise RuntimeError("el archivo descargado no coincide con su huella")
    path = os.path.join(work, name)
    with open(path, "wb") as fh:
        fh.write(content)
    return path


def scan_api(job, work):
    """S13-1: ZAP prueba cada ruta de la definición OpenAPI contra la dirección del activo."""
    problem = public_target(job.source["url"])
    if problem:
        raise RuntimeError(problem)
    out = os.path.join(work, "out")
    os.makedirs(out, mode=0o777)
    spec = download(job, "/zap/wrk", "openapi-spec")
    cmd = ["zap-api-scan.py", "-t", spec, "-f", "openapi", "-O", job.source["url"], "-J", "zap.json", "-I"]
    if job.source.get("auth_header"):
        # La sesión del usuario de prueba va como cabecera en cada pedido (no queda en el registro).
        value = job.source["auth_header"].replace('"', "")
        cmd += ["-z", f'-config replacer.full_list(0).description=tfa -config replacer.full_list(0).enabled=true -config replacer.full_list(0).matchtype=REQ_HEADER -config replacer.full_list(0).matchstr=Authorization -config replacer.full_list(0).regex=false -config "replacer.full_list(0).replacement={value}"']
        job.source["auth_header"] = None
    job.log(f"ZAP de API sobre {job.source['url']}" + (" con usuario de prueba" if len(cmd) > 10 else ""))
    run(cmd, job, "/zap/wrk", ok_codes=(0, 1, 2))
    os.remove(spec)
    path = "/zap/wrk/zap.json"
    if os.path.exists(path):
        shutil.move(path, f"{out}/zap.json")
        job.log("zap_api: listo")
        return [f"{out}/zap.json"]
    return []


def mobsf(method, path, fields=None, file=None):
    boundary = uuid.uuid4().hex
    body = b""
    for k, v in (fields or {}).items():
        body += f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode()
    if file:
        name, content = file
        body += f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{name}\"\r\nContent-Type: application/octet-stream\r\n\r\n".encode() + content + b"\r\n"
    body += f"--{boundary}--\r\n".encode()
    req = urllib.request.Request(MOBSF_URL + path, data=body, method=method, headers={"Authorization": MOBSF_KEY, "Content-Type": f"multipart/form-data; boundary={boundary}"})
    with urllib.request.urlopen(req, timeout=1800) as res:
        return json.loads(res.read() or b"{}")


def scan_mobile(job, work):
    """S13-2: la app se analiza en el contenedor de MobSF y se borra de él al terminar."""
    out = os.path.join(work, "out")
    os.makedirs(out)
    path = download(job, work, job.source.get("name") or "app.apk")
    with open(path, "rb") as fh:
        content = fh.read()
    job.log(f"MobSF: subiendo {job.source.get('name')}")
    up = mobsf("POST", "/api/v1/upload", file=(os.path.basename(path), content))
    digest = up["hash"]
    try:
        mobsf("POST", "/api/v1/scan", {"hash": digest})
        report = mobsf("POST", "/api/v1/report_json", {"hash": digest})
        with open(f"{out}/mobsf.json", "w") as fh:
            json.dump(report, fh)
        job.log("mobsf: listo")
        return [f"{out}/mobsf.json"]
    finally:
        try:
            mobsf("POST", "/api/v1/delete_scan", {"hash": digest})
            job.log("MobSF: archivo y análisis borrados")
        except Exception as exc:
            job.log(f"MobSF: no se pudo borrar el análisis ({exc})")


def aws_read_only(creds):
    """Antes de usar las credenciales de AWS se comprueba que no puedan escribir (S13-3)."""
    import boto3  # viene en la imagen de Prowler
    session = boto3.Session(aws_access_key_id=creds["access_key_id"], aws_secret_access_key=creds["secret_access_key"])
    arn = session.client("sts").get_caller_identity()["Arn"]
    if ":assumed-role/" in arn:
        parts = arn.split(":")
        role = parts[5].split("/")[1]
        arn = f"arn:aws:iam::{parts[4]}:role/{role}"
    result = session.client("iam").simulate_principal_policy(PolicySourceArn=arn, ActionNames=["s3:PutObject", "ec2:TerminateInstances", "iam:CreateUser", "rds:DeleteDBInstance"])
    allowed = [r["EvalActionName"] for r in result["EvaluationResults"] if r["EvalDecision"] == "allowed"]
    if allowed:
        raise RuntimeError("las credenciales pueden escribir (" + ", ".join(allowed) + "); usa una de solo lectura (SecurityAudit o ReadOnlyAccess)")


def scan_cloud(job, work):
    """S13-3: Prowler revisa la configuración de la nube con credenciales de solo lectura."""
    out = os.path.join(work, "out")
    os.makedirs(out)
    provider, creds = job.source["provider"], job.source.get("credentials") or {}
    job.source["credentials"] = None
    env = {}
    cmd = ["prowler", provider, "--output-formats", "json-ocsf", "--output-directory", out, "--output-filename", "prowler", "--no-banner"]
    if provider == "aws":
        aws_read_only(creds)
        job.log("AWS: credenciales de solo lectura comprobadas")
        env = {"AWS_ACCESS_KEY_ID": creds["access_key_id"], "AWS_SECRET_ACCESS_KEY": creds["secret_access_key"]}
    elif provider == "azure":
        env = {"AZURE_CLIENT_ID": creds["client_id"], "AZURE_TENANT_ID": creds["tenant_id"], "AZURE_CLIENT_SECRET": creds["client_secret"]}
        cmd += ["--sp-env-auth"]
    else:
        key = os.path.join(work, "gcp.json")
        with open(key, "w") as fh:
            fh.write(creds.get("service_account_json", "{}"))
        cmd += ["--credentials-file", key]
    job.log(f"Prowler sobre {provider}")
    # Prowler devuelve 3 cuando hay hallazgos que fallan: el escaneo igual es correcto.
    run(cmd, job, work, env=env, ok_codes=(0, 3))
    found = [os.path.join(out, f) for f in os.listdir(out) if f.endswith(".ocsf.json")]
    if found:
        job.log("prowler: listo")
    return found[:1]


def handle(data, config):
    job = Job(data)
    work = tempfile.mkdtemp(prefix=f"tfa-{job.id}-")
    try:
        kind = job.source.get("type")
        if kind == "api":
            files, commit = scan_api(job, work), None
        elif kind == "movil":
            files, commit = scan_mobile(job, work), None
        elif kind == "nube":
            files, commit = scan_cloud(job, work), None
        elif KIND == "dast":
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
            print(f"Sin conexión con GestivaPro ({exc}); reintento.", file=sys.stderr, flush=True)
        time.sleep(POLL)


if __name__ == "__main__":
    main()
