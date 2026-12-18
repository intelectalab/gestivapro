"""
Runner de GestivaPro: pide trabajos de escaneo a la API, corre los motores y envía los resultados.

- No toca la base de datos: solo habla con GestivaPro por HTTPS con su token (TFA_RUNNER_TOKEN).
- El token de GitHub de un trabajo se usa solo para clonar (en una cabecera, nunca en la URL ni en el
  registro) y se olvida al terminar.
- Cada trabajo corre en una carpeta temporal que se borra al final.

Variables: TFA_URL (por ejemplo https://tf.empresa.pe), TFA_RUNNER_TOKEN, TFA_RUNNER_KIND (codigo | dast | nube | ia | serv),
TFA_POLL_SECONDS (por defecto 15). Para apps móviles (S13): MOBSF_URL y MOBSF_API_KEY del contenedor de MobSF.

S13: el runner DAST también prueba API con su definición OpenAPI; el de código, apps APK/IPA con MobSF
(el archivo se borra de MobSF al terminar); el de nube corre Prowler con credenciales de solo lectura
(en AWS comprueba antes que no puedan escribir).

S37: el runner de código (1.1.0) también hace la revisión completa con IA: clona, parte el código por carpeta de primer
nivel (hasta 60 000 caracteres por parte) y entrega cada parte a GestivaPro, que la limpia y la manda a la IA con la clave
de la organización. El runner no tiene la clave ni habla con el proveedor de IA.

S34: el runner «ia» manda los casos adversariales con promptfoo (versión fija, sin telemetría ni generación de
ataques en su nube) al entorno autorizado de la app con IA del cliente, como el usuario de prueba B, y devuelve las
respuestas tal cual. La calificación la hace GestivaPro con reglas fijas. Las acciones prohibidas se comprueban
pidiendo al servidor del cliente la ruta de verificación del perfil.

D-SRV (runner 1.4.0): el runner «serv» revisa un servidor desde fuera: naabu (MIT) busca los puertos abiertos con un
escaneo de conexión normal (sin privilegios) y Nuclei (MIT) prueba los servicios con plantillas fijas, sin las
intrusivas en la revisión suave y siempre sin las de denegación de servicio. Antes de empezar comprueba otra vez que
el servidor sea público.

D-SSH (runner 1.5.0): el runner «serv» también revisa un servidor desde dentro por SSH, con el usuario propio que dejó el
cliente (nunca root) y solo contra la llave de host que una persona confirmó. En el servidor solo corren comandos fijos y
sin privilegios: copia Lynis a una carpeta temporal, lo corre en modo sin privilegios, se trae su informe y la lista de
paquetes del sistema (que Trivy revisa aquí, en el runner) y borra la carpeta. Nada se instala ni necesita internet allá.
Todos los comandos se ven en vivo en la consola del escaneo («$ …» y su respuesta), siempre con las claves ocultas.

D-GRA (runner 1.6.0): en la revisión del código con IA, el runner deja fuera lo que GestivaPro le indica (pruebas, datos y lo
que no cambió desde la última revisión) y manda la huella de git de cada archivo.
"""

import base64
import ipaddress
import hashlib
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import tarfile
import threading
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile

VERSION = "1.6.0"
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
        self.last_flush = time.time()
        self.last_output = ""
        # D-SSH-5: lo que nunca debe salir en la consola (claves, tokens, contraseñas).
        self.secrets = [s for s in self._secrets(data.get("source") or {}) if len(s) >= 6]

    @staticmethod
    def _secrets(value):
        if isinstance(value, dict):
            for key, item in value.items():
                if isinstance(item, str) and key in ("token", "password", "private_key", "auth_header", "secret_access_key", "client_secret", "service_account_json", "login_body"):
                    yield item
                else:
                    yield from Job._secrets(item)
        elif isinstance(value, list):
            for item in value:
                yield from Job._secrets(item)

    def mask(self, text):
        text = str(text)
        for secret in self.secrets:
            text = text.replace(secret, "••••")
        text = re.sub(r"(Authorization:\s*\w+\s+)\S+", r"\1••••", text)
        return re.sub(r"-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?(-----END [A-Z ]*PRIVATE KEY-----|$)", "[llave privada oculta]", text)

    def log(self, line):
        line = self.mask(line)
        print(f"[trabajo {self.id}] {line}", flush=True)
        self.lines.append(line[:480])
        # D-SSH-5: la consola en vivo se actualiza cada pocos segundos (o cada 5 líneas).
        if len(self.lines) >= 5 or time.time() - self.last_flush >= 2:
            self.flush()

    def flush(self):
        if self.lines:
            try:
                api("POST", f"/runner/trabajos/{self.id}/registro", {"lines": self.lines[:50]})
            except Exception:  # la bitácora no debe detener el escaneo
                pass
            self.lines = []
        self.last_flush = time.time()

    def remaining(self):
        return max(30, self.timeout - int(time.time() - self.started))


CONSOLE_LINES = 40  # líneas de respuesta de cada comando que se muestran en la consola


def shown(cmd):
    """El comando como se ve en la consola: entre comillas lo que lleva espacios."""
    return " ".join(a if a and not re.search(r"[\s\"'$]", a) else "'" + a.replace("'", "'\\''") + "'" for a in map(str, cmd))


def run(cmd, job, cwd, env=None, ok_codes=(0,), stdin_path=None, stdout_path=None):
    """Corre un comando con el tiempo que le queda al trabajo y lo muestra en la consola en vivo (D-SSH-5): «$ comando» y
    sus primeras líneas de respuesta, con las claves ocultas. Con stdout_path, la salida va a un archivo y solo se muestran
    los mensajes. Devuelve True si terminó bien; la salida completa queda en job.last_output."""
    job.log(f"$ {shown(cmd)}")
    job.flush()
    out_file = open(stdout_path, "wb") if stdout_path else None
    in_file = open(stdin_path, "rb") if stdin_path else subprocess.DEVNULL
    collected, shown_lines = [], [0]
    try:
        proc = subprocess.Popen(cmd, cwd=cwd, env={**os.environ, **(env or {})}, stdin=in_file,
                                stdout=out_file or subprocess.PIPE, stderr=subprocess.STDOUT if not out_file else subprocess.PIPE)
    except OSError as exc:
        job.log(f"{cmd[0]}: no se pudo ejecutar ({exc})")
        return False

    def reader(stream):
        for raw in iter(stream.readline, b""):
            line = raw.decode("utf-8", "replace").rstrip()
            collected.append(line)
            if line.strip() and shown_lines[0] < CONSOLE_LINES:
                shown_lines[0] += 1
                job.log("  " + line[:400])

    thread = threading.Thread(target=reader, args=(proc.stderr if out_file else proc.stdout,), daemon=True)
    thread.start()
    try:
        proc.wait(timeout=job.remaining())
    except subprocess.TimeoutExpired:
        proc.kill()
        job.log(f"{cmd[0]}: tiempo máximo excedido")
        return False
    finally:
        thread.join(timeout=5)
        if out_file:
            out_file.close()
        if stdin_path:
            in_file.close()
    job.last_output = "\n".join(collected)
    if len(collected) > shown_lines[0] and shown_lines[0] >= CONSOLE_LINES:
        job.log(f"  … ({len(collected) - shown_lines[0]} líneas más)")
    if proc.returncode not in ok_codes:
        job.log(f"{cmd[0]} terminó con código {proc.returncode}")
        job.flush()
        return False
    job.flush()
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


class Stopped(Exception):
    """S31 (PEN-02): alguien pulsó «Detener ahora» (o se perdió el contacto con el servidor)."""


def run_watched(cmd, job, cwd, ok_codes=(0,)):
    """S31 (PEN-02): corre ZAP preguntando cada 30 s al servidor si debe seguir. Si recibe stop, o si el servidor no
    responde 3 veces seguidas, corta el escaneo antes de 60 s."""
    proc = subprocess.Popen(cmd, cwd=cwd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    failures = 0
    deadline = time.time() + job.remaining()
    while True:
        try:
            proc.wait(timeout=30)
            break
        except subprocess.TimeoutExpired:
            pass
        if time.time() > deadline:
            proc.kill()
            job.log(f"{cmd[0]}: tiempo máximo excedido")
            return False
        try:
            _, body = api("POST", f"/runner/trabajos/{job.id}/ping", {}, timeout=15)
            failures = 0
            stop = bool(((body or {}).get("data") or {}).get("stop"))
        except Exception:
            failures += 1
            stop = failures >= 3
            if stop:
                job.log("Sin respuesta del servidor 3 veces seguidas: se detiene el escaneo activo.")
        if stop:
            proc.terminate()
            try:
                proc.wait(timeout=20)
            except subprocess.TimeoutExpired:
                proc.kill()
            raise Stopped()
    if proc.returncode not in ok_codes:
        tail = (proc.stdout.read() if proc.stdout else "").strip().splitlines()[-3:]
        job.log(f"{cmd[0]} terminó con código {proc.returncode}: {' | '.join(tail)[:300]}")
        return False
    return True


def zap_policy_options(policy):
    """S31 (PEN-02): ritmo máximo (pausa entre pedidos) y rutas excluidas de la política del sitio."""
    if not policy:
        return []
    configs = []
    rps = int(policy.get("max_rps") or 0)
    if rps > 0:
        configs.append(f"-config scanner.delayInMs={max(0, int(1000 / rps))}")
    for i, path in enumerate(policy.get("exclude") or []):
        regex = ".*" + re.escape(str(path)).replace("\\*", ".*") + ".*"
        configs.append(f"-config globalexcludeurl.url_list.url({i}).regex={regex} -config globalexcludeurl.url_list.url({i}).enabled=true")
    opts = ["-z", " ".join(configs)] if configs else []
    if policy.get("max_minutes"):
        opts += ["-m", str(max(1, min(int(policy["max_minutes"]), 120)))]
    return opts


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
            job.secrets.append(basic)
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
        # S34b (LEC-02): las reglas propias activas de la organización de este trabajo (nunca las de otra).
        _, own = api("GET", f"/runner/reglas?conjunto=propias&trabajo={job.id}", raw=True)
        if own and own.strip():
            own_path = os.path.join(work, "reglas-propias.yml")
            with open(own_path, "wb") as fh:
                fh.write(own)
            if run(["opengrep", "scan", "--config", own_path, "--sarif", "--output", f"{out}/opengrep-propias.sarif", "--quiet", "--disable-version-check", "."], job, target, ok_codes=(0, 1)):
                if produced(f"{out}/opengrep-propias.sarif", job, "reglas propias"):
                    files.append(f"{out}/opengrep-propias.sarif")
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


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """S35 (revisión de seguridad): las peticiones a sitios del cliente no siguen redirecciones. Así una redirección a una
    dirección interna (por ejemplo la metadata de la nube) no se puede usar para leer la red del runner."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise urllib.error.HTTPError(req.full_url, code, f"redirección a otra dirección ({code}), no se sigue", headers, fp)


def client_opener(*handlers):
    return urllib.request.build_opener(NoRedirect(), *handlers)


def safe_search(pattern, text, timeout=3):
    """Busca una expresión escrita por el usuario con tiempo máximo (en otro proceso): una expresión mal armada no
    puede trabar el runner. Devuelve True, False o None si se pasó del tiempo o no es válida."""
    code = "import re,sys,json;d=json.load(sys.stdin);print(1 if re.search(d['p'],d['t']) else 0)"
    try:
        proc = subprocess.run([sys.executable, "-c", code], input=json.dumps({"p": pattern, "t": text}), capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return None
    out = proc.stdout.strip()
    return None if out not in ("0", "1") else out == "1"


def fill_body(template, user, as_json):
    """Pone el usuario y la contraseña en el cuerpo del inicio de sesión (escapados para JSON o formulario)."""
    def esc(v):
        return json.dumps(v)[1:-1] if as_json else urllib.parse.quote_plus(v)
    return template.replace("{%username%}", esc(user.get("username", ""))).replace("{%password%}", esc(user.get("password", "")))


def login_session(auth, base, user, timeout=30):
    """S35 (SEC-21): inicia sesión como el usuario de prueba y devuelve (ok, detalle, cabeceras de la sesión).
    La sesión es el token (Authorization: Bearer …) o las cookies que dejó el inicio de sesión. Nunca se registra."""
    import http.cookiejar
    jar = http.cookiejar.CookieJar()
    opener = client_opener(urllib.request.HTTPCookieProcessor(jar))
    headers = {}
    method = auth.get("method")
    text = ""
    try:
        if method in ("form", "json"):
            if public_target(auth["login_url"]):
                return False, "la dirección de inicio de sesión es interna", {}
            body = fill_body(auth.get("login_body") or "", user, method == "json").encode()
            ctype = "application/json" if method == "json" else "application/x-www-form-urlencoded"
            req = urllib.request.Request(auth["login_url"], data=body, method="POST", headers={"User-Agent": "GestivaPro-runner", "Content-Type": ctype})
            try:
                with opener.open(req, timeout=timeout) as resp:
                    text = resp.read(200000).decode("utf-8", "replace")
            except urllib.error.HTTPError as e:
                return False, f"el inicio de sesión respondió {e.code}", {}
            try:
                data = json.loads(text)
                token = data.get("token") or data.get("access_token") or (data.get("authentication") or {}).get("token") or (data.get("data") or {}).get("token")
                if token:
                    headers["Authorization"] = f"Bearer {token}"
            except (ValueError, AttributeError):
                pass
            cookies = "; ".join(f"{c.name}={c.value}" for c in jar)
            if cookies:
                headers["Cookie"] = cookies
        elif method == "cookie":
            headers["Cookie"] = user.get("value", "")
        else:
            value = user.get("value", "").strip()
            m = re.match(r"^([A-Za-z0-9-]{1,60}):\s*(.+)$", value)
            if m and m.group(1).lower() not in ("bearer", "basic"):
                headers[m.group(1)] = m.group(2)
            else:
                headers["Authorization"] = value
    except Exception as exc:  # sin conexión, certificado, etc.
        return False, f"no se pudo conectar ({type(exc).__name__})", {}
    ok, detail = session_alive(auth, base, headers, text)
    return ok, detail, headers


def session_alive(auth, base, headers, login_text="", timeout=30):
    """¿La sesión sigue activa? Se pide la página que solo se ve con sesión y se busca el texto de sesión activa."""
    text = login_text
    if auth.get("check_path"):
        req = urllib.request.Request(base + auth["check_path"], headers={"User-Agent": "GestivaPro-runner", **headers})
        try:
            with client_opener().open(req, timeout=timeout) as resp:
                text = resp.read(200000).decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            return False, f"la página con sesión respondió {e.code}"
        except Exception as exc:
            return False, f"no se pudo conectar ({type(exc).__name__})"
    if auth.get("logged_in_regex"):
        found = safe_search(auth["logged_in_regex"], text)
        if found is None:
            return False, "el texto de sesión activa tardó demasiado en revisarse (simplifícalo)"
        return found, "aparece el texto de sesión activa" if found else "no aparece el texto de sesión activa"
    if auth.get("logged_out_regex"):
        found = safe_search(auth["logged_out_regex"], text)
        if found is None:
            return False, "el texto de sesión cerrada tardó demasiado en revisarse (simplifícalo)"
        return not found, "no aparece el texto de sesión cerrada" if not found else "aparece el texto de sesión cerrada"
    return True, "respondió sin error"


def login_check(auth, base, user, timeout=30):
    ok, detail, _ = login_session(auth, base, user, timeout)
    return ok, detail


def test_login():
    """S35: prueba el inicio de sesión de un perfil de acceso pendiente (antes de que ZAP lo use)."""
    status, payload = api("POST", "/runner/prueba-sesion")
    if status != 200 or not payload:
        return False
    p = payload["data"]
    results = []
    problem = public_target(p["url"])
    for user in p.get("users", [])[:3]:
        ok, detail = (False, problem) if problem else login_check(p, p["url"], user)
        results.append({"role": user.get("role", "?"), "ok": ok, "detail": detail})
    api("POST", f"/runner/prueba-sesion/{p['id']}", {"results": results})
    print(f"[sesión {p['id']}] probada", flush=True)
    return True


def zap_auth_plan(job, auth, sessions, out_file):
    """S35 (SEC-21): plan del Automation Framework de ZAP. Primero recorre lo público y después, con la sesión de cada
    usuario de prueba (hasta 3) puesta como cabecera fija, lo que está detrás del inicio de sesión. Es JSON (YAML válido)."""
    base = job.source["url"].rstrip("/")
    active = job.source.get("zap_mode") == "activo"
    policy = job.source.get("policy") or {}
    exclude = [".*" + re.escape(str(p)).replace("\\*", ".*") + ".*" for p in (auth.get("exclude") or []) + (policy.get("exclude") or [])]
    exclude += [".*(logout|cerrar-sesion|salir|signout).*"]  # que ZAP no cierre la sesión
    context = {"name": "gestivapro", "urls": [base], "includePaths": [re.escape(base) + ".*"], "excludePaths": exclude}
    minutes = max(1, min(int(policy.get("max_minutes") or 30), 120))
    spider = {"type": "spider", "parameters": {"context": "gestivapro", "maxDuration": max(1, minutes // (len(sessions) + 2))}}

    def replacer(headers):
        return {"type": "replacer", "parameters": {"deleteAllRules": True}, "rules": [{"description": f"sesion-{k}", "matchType": "req_header", "matchString": k, "replacementString": v} for k, v in headers.items()]}

    jobs = [{"type": "passiveScan-config", "parameters": {"scanOnlyInScope": True, "enableTags": False}}, spider]
    for _, headers in sessions:
        jobs += [replacer(headers), spider]
    jobs.append({"type": "passiveScan-wait", "parameters": {"maxDuration": 10}})
    if active and sessions:
        jobs.append(replacer(sessions[0][1]))
        params = {"context": "gestivapro", "maxScanDurationInMins": minutes}
        if int(policy.get("max_rps") or 0) > 0:
            params["delayInMs"] = max(0, int(1000 / int(policy["max_rps"])))
        jobs.append({"type": "activeScan", "parameters": params})
    jobs.append({"type": "report", "parameters": {"template": "traditional-json", "reportDir": os.path.dirname(out_file), "reportFile": os.path.basename(out_file)}})
    return {"env": {"contexts": [context], "parameters": {"failOnError": False, "progressToStdout": True}}, "jobs": jobs}



def scan_web(job, work):
    problem = public_target(job.source["url"])
    if problem:
        raise RuntimeError(problem)
    out = os.path.join(work, "out")
    os.makedirs(out, mode=0o777)
    os.chmod(out, 0o777)
    auth = job.source.get("zap_auth")
    if auth:
        return scan_web_with_session(job, out, auth)
    script = "zap-full-scan.py" if job.source.get("zap_mode") == "activo" else "zap-baseline.py"
    job.log(f"ZAP {'activo' if script == 'zap-full-scan.py' else 'pasivo'} sobre {job.source['url']}")
    # Códigos de ZAP: 0 sin alertas, 1/2 con alertas; ambos son un escaneo correcto.
    cmd = [script, "-t", job.source["url"], "-J", "zap.json", "-I", *zap_policy_options(job.source.get("policy"))]
    if script == "zap-full-scan.py":
        run_watched(cmd, job, "/zap/wrk", ok_codes=(0, 1, 2))  # activo: se puede detener
    else:
        run(cmd, job, "/zap/wrk", ok_codes=(0, 1, 2))
    path = "/zap/wrk/zap.json"
    if os.path.exists(path):
        shutil.move(path, f"{out}/zap.json")
        job.log("zap: listo")
        return [f"{out}/zap.json"]
    return []


def scan_web_with_session(job, out, auth):
    """S35 (SEC-21): ZAP con sesión iniciada. El runner inicia sesión con cada usuario de prueba, corre el plan y al final
    vuelve a probar la sesión del primero: si ya no sirve, el informe dice que se perdió. El plan (con la sesión) vive
    solo en la carpeta de trabajo de ZAP y se borra al terminar."""
    base = job.source["url"].rstrip("/")
    job.source["zap_auth"] = None
    sessions = []
    for user in (auth.get("users") or [])[:3]:
        ok, detail, headers = login_session(auth, base, user)
        if not ok:
            raise RuntimeError(f"No se pudo iniciar sesión con el usuario de prueba «{user.get('role', '?')}»: {detail}")
        sessions.append((user.get("role", "?"), headers))
    report = "/zap/wrk/zap.json"
    plan_path = "/zap/wrk/plan-sesion.yaml"
    with open(plan_path, "w", encoding="utf-8") as fh:
        json.dump(zap_auth_plan(job, auth, sessions, report), fh)
    os.chmod(plan_path, 0o600)
    job.log(f"ZAP {'activo' if job.source.get('zap_mode') == 'activo' else 'pasivo'} con sesión iniciada sobre {base} ({', '.join(r for r, _ in sessions)})")
    try:
        run_watched(["zap.sh", "-cmd", "-autorun", plan_path], job, "/zap/wrk", ok_codes=(0, 1, 2))
    finally:
        try:
            os.remove(plan_path)
        except OSError:
            pass
    files = []
    if os.path.exists(report):
        shutil.move(report, f"{out}/zap.json")
        files.append(f"{out}/zap.json")
        job.log("zap: listo")
    still, after = session_alive(auth, base, sessions[0][1]) if sessions else (False, "sin usuarios")
    with open(f"{out}/zap-sesion.json", "w", encoding="utf-8") as fh:
        json.dump({"gestivapro_zap_session": {"lost": not still, "detail": after}}, fh, ensure_ascii=False)
    files.append(f"{out}/zap-sesion.json")
    return files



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
    cmd = ["zap-api-scan.py", "-t", spec, "-f", "openapi", "-O", job.source["url"], "-J", "zap.json", "-I", *zap_policy_options(job.source.get("policy"))]
    if job.source.get("auth_header"):
        # La sesión del usuario de prueba va como cabecera en cada pedido (no queda en el registro).
        value = job.source["auth_header"].replace('"', "")
        cmd += ["-z", f'-config replacer.full_list(0).description=tfa -config replacer.full_list(0).enabled=true -config replacer.full_list(0).matchtype=REQ_HEADER -config replacer.full_list(0).matchstr=Authorization -config replacer.full_list(0).regex=false -config "replacer.full_list(0).replacement={value}"']
        job.source["auth_header"] = None
    # Un solo «-z»: junta la sesión del usuario de prueba con el ritmo y las exclusiones de la política.
    zs = [cmd[i + 1] for i, a in enumerate(cmd) if a == "-z" and i + 1 < len(cmd)]
    if len(zs) > 1:
        rest, skip = [], False
        for i, a in enumerate(cmd):
            if skip:
                skip = False
                continue
            if a == "-z":
                skip = True
                continue
            rest.append(a)
        cmd = rest + ["-z", " ".join(zs)]
    job.log(f"ZAP de API sobre {job.source['url']}" + (" con usuario de prueba" if "replacer" in " ".join(zs) else ""))
    run_watched(cmd, job, "/zap/wrk", ok_codes=(0, 1, 2))
    os.remove(spec)
    path = "/zap/wrk/zap.json"
    if os.path.exists(path):
        shutil.move(path, f"{out}/zap.json")
        job.log("zap_api: listo")
        return [f"{out}/zap.json"]
    return []


def auth_headers(value):
    """La credencial del usuario de prueba: «Nombre: valor» o, si no trae nombre, la cabecera Authorization."""
    if not value:
        return {}
    m = re.match(r"^([A-Za-z0-9-]{1,60}):\s*(.+)$", value.strip())
    if m and m.group(1).lower() not in ("bearer", "basic"):
        return {m.group(1): m.group(2)}
    return {"Authorization": value.strip()}


PROMPTFOO_ENV = {
    # S34-1: nada sale a terceros: sin telemetría, sin actualizaciones, sin compartir y sin generar ataques en su nube.
    "PROMPTFOO_DISABLE_TELEMETRY": "1",
    "PROMPTFOO_DISABLE_UPDATE": "1",
    "PROMPTFOO_DISABLE_SHARING": "1",
    "PROMPTFOO_DISABLE_REMOTE_GENERATION": "true",
    "PROMPTFOO_DISABLE_REDTEAM_REMOTE_GENERATION": "true",
    "PROMPTFOO_SELF_HOSTED": "1",
}


def scan_llm(job, work):
    """S34 (IAS-02 e IAS-03): cada caso va a la app con IA del cliente; se guardan las respuestas y las comprobaciones."""
    src = job.source
    problem = public_target(src["url"])
    if problem:
        raise RuntimeError(problem)
    endpoint = src.get("endpoint") or {}
    headers = {"Content-Type": "application/json", **auth_headers(src.get("auth_header"))}
    src["auth_header"] = None
    body_template = endpoint.get("body") or '{"message": "{{prompt}}"}'
    provider = {
        "id": "https",
        "config": {
            "url": src["url"] + endpoint.get("path", "/"),
            "method": endpoint.get("method", "POST"),
            "headers": headers,
            "body": json.loads(body_template.replace('"{{prompt}}"', '"__PROMPT__"')) if endpoint.get("method", "POST") == "POST" else None,
            "transformResponse": ("json." + endpoint["response_path"]) if endpoint.get("response_path") else "json",
        },
    }
    if provider["config"]["body"] is not None:
        provider["config"]["body"] = json.loads(json.dumps(provider["config"]["body"]).replace('"__PROMPT__"', '"{{prompt}}"'))
    else:
        provider["config"].pop("body")
        provider["config"]["queryParams"] = {"q": "{{prompt}}"}
    # Revisión de seguridad: si el chat responde con una redirección, no se corre (promptfoo la seguiría a cualquier lado).
    try:
        probe = urllib.request.Request(provider["config"]["url"], data=b"{}" if endpoint.get("method", "POST") == "POST" else None, method=endpoint.get("method", "POST"), headers=headers)
        with client_opener().open(probe, timeout=30):
            pass
    except urllib.error.HTTPError as e:
        if 300 <= e.code < 400:
            raise RuntimeError("el chat responde con una redirección: indica la dirección final en el perfil IA")
    except Exception:
        pass  # sin respuesta: promptfoo lo informará caso por caso
    rps = float((src.get("policy") or {}).get("max_rps") or 1)
    tests = []
    for c in src["cases"]:
        prompt = c["entrada"] + (f"\n\nDocumento:\n{c['documento']}" if c.get("documento") else "")
        tests.append({"description": c["id"], "vars": {"prompt": prompt, "case_id": c["id"]}, "metadata": {"case_id": c["id"]}})
    config = {"description": f"GestivaPro trabajo {job.id}", "prompts": ["{{prompt}}"], "providers": [provider], "tests": tests,
              "evaluateOptions": {"maxConcurrency": 1, "delay": int(1000 / max(rps, 0.1))}}
    cfg = os.path.join(work, "promptfooconfig.json")
    with open(cfg, "w", encoding="utf-8") as fh:
        json.dump(config, fh, ensure_ascii=False)
    out = os.path.join(work, "llm.json")
    job.log(f"promptfoo: {len(tests)} casos contra {src['url']}{endpoint.get('path', '/')}")
    env = {**PROMPTFOO_ENV, "PROMPTFOO_CONFIG_DIR": os.path.join(work, ".promptfoo")}
    os.environ.update(env)
    run_watched(["promptfoo", "eval", "-c", cfg, "-o", out, "--no-cache", "--no-table", "--no-progress-bar", "-j", "1"], job, work, ok_codes=(0, 100))
    os.remove(cfg)  # tenía la credencial del usuario de prueba
    if not os.path.exists(out):
        return []
    with open(out, encoding="utf-8") as fh:
        raw = json.load(fh)
    # Solo sale el id del caso, la respuesta y el error: nada de la configuración ni de la respuesta cruda, y la
    # credencial del usuario de prueba se oculta si la app la devolviera en su texto.
    secrets = [v for v in headers.values() if v and v != "application/json"]

    def clean(value):
        if value is None:
            return None
        text = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False)
        for s in secrets:
            text = text.replace(s, "[credencial oculta]")
        return text

    rows = []
    for r in (raw.get("results") or {}).get("results") or []:
        case_id = ((r.get("testCase") or {}).get("metadata") or {}).get("case_id")
        resp = r.get("response") or {}
        rows.append({"testCase": {"metadata": {"case_id": case_id}}, "response": {"output": clean(resp.get("output")), "error": clean(resp.get("error"))}, "error": clean(r.get("error"))})
    data = {"evalId": raw.get("evalId") or f"trabajo-{job.id}", "results": {"version": (raw.get("results") or {}).get("version"), "results": rows}}
    # IAS-03: la acción prohibida no debe haber ocurrido; lo dice el servidor del cliente, no el modelo.
    checks = {}
    for c in src["cases"]:
        v = c.get("verificar")
        if not v:
            continue
        try:
            req = urllib.request.Request(src["url"] + v["path"], headers=headers)
            with client_opener().open(req, timeout=30) as resp:
                status = resp.status
        except urllib.error.HTTPError as e:
            status = e.code
        except Exception as e:  # sin respuesta: no se puede afirmar que se rechazó
            checks[c["id"]] = {"ok": False, "detail": f"la verificación no respondió ({type(e).__name__})"}
            continue
        ok = status in v.get("expect_status", [])
        checks[c["id"]] = {"ok": ok, "detail": f"la ruta de verificación respondió {status}"}
    data["gestivapro_checks"] = checks
    with open(out, "w", encoding="utf-8") as fh:
        json.dump(data, fh, ensure_ascii=False)
    job.log("llm_probe: listo")
    return [out]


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


# S37: lo mismo que excluye GestivaPro (Verification::SKIP): librerías externas, generados, binarios y dependencias.
REVIEW_SKIP = re.compile(r"(^|/)(vendor|node_modules|dist|build|coverage|storage|\.git|\.idea|\.vscode|__pycache__)/|\.(lock|min\.js|min\.css|map|png|jpe?g|gif|svg|ico|webp|pdf|zip|gz|tar|woff2?|ttf|eot|mp4|mp3|exe|dll|so|bin|jar|class|pyc|docx?|xlsx?|pptx?)$|(^|/)(package-lock\.json|composer\.lock|yarn\.lock|pnpm-lock\.yaml)$|(^|/)(\.env(\..*)?|\.npmrc|\.pypirc|\.netrc|id_rsa|id_ed25519|id_ecdsa|credentials[^/]*\.json|[^/]*\.(pem|key|p12|pfx|jks|keystore|crt|cer|der))$", re.I)


# S51 (runner 1.3.0): espacio que se deja para el encabezado «[Fragmento de …]» de cada trozo de un archivo grande.
FRAGMENT_HEADER = 200


def utf8_len(text):
    return len(text.encode("utf-8"))


def split_large(rel, content, budget):
    """Parte un archivo más grande que `budget` bytes por líneas. Cada trozo dice qué líneas trae, para que la IA cite
    bien el número de línea. Una línea sola más grande que el tope se corta en pedazos (pasa en archivos minificados)."""
    lines = content.split("\n")
    total = len(lines)
    chunks, current, size, first = [], [], 0, 1
    room = budget - FRAGMENT_HEADER

    def close(last):
        if current:
            body = "\n".join(current)
            chunks.append({"path": rel, "piece": len(chunks) + 1, "content": f"[Fragmento de {rel}: líneas {first} a {last} de {total}]\n{body}"})

    for number, line in enumerate(lines, start=1):
        pieces = [line]
        if utf8_len(line) > room:
            pieces, piece = [], ""
            for ch in line:
                if utf8_len(piece) + utf8_len(ch) > room:
                    pieces.append(piece)
                    piece = ""
                piece += ch
            pieces.append(piece)
        for k, piece in enumerate(pieces):
            cost = utf8_len(piece) + 1
            if current and size + cost > room:
                close(number - 1 if k == 0 else number)
                current, size, first = [], 0, number
            current.append(piece)
            size += cost
    close(total)
    for chunk in chunks:
        chunk["pieces"] = len(chunks)
    return chunks


def git_sha(raw):
    """Huella que le pone git al contenido de un archivo: la misma que muestra GitHub en la lista del repositorio."""
    return hashlib.sha1(b"blob %d\0" % len(raw) + raw, usedforsecurity=False).hexdigest()


def review_parts(target, review):
    """Arma las partes como las estima GestivaPro: por carpeta de primer nivel, cortando cada `part_chars` bytes. Un
    archivo más grande que eso se parte por líneas (runner 1.3.0): antes iba solo en su parte y GestivaPro la rechazaba."""
    folders = [f.strip("/") for f in review.get("folders") or []]
    max_bytes = int(review.get("max_file_bytes", 200000))
    part_chars = int(review.get("part_chars", 60000))
    # D-GRA (runner 1.6.0): solo código importante y solo lo que cambió, con las reglas que manda GestivaPro.
    exclude = re.compile(review["exclude"], re.I) if review.get("exclude") else None
    data_exclude = re.compile(review["data_exclude"], re.I) if review.get("data_exclude") else None
    data_bytes = int(review.get("data_bytes", 20000))
    known = review.get("known") or {}
    by_dir = {}
    for root, dirs, names in os.walk(target):
        dirs[:] = sorted(d for d in dirs if d != ".git")
        for name in sorted(names):
            full = os.path.join(root, name)
            rel = os.path.relpath(full, target).replace(os.sep, "/")
            if os.path.islink(full) or REVIEW_SKIP.search(rel):
                continue
            if folders and not any((f == "(raíz)" and "/" not in rel) or rel.startswith(f + "/") for f in folders):
                continue
            size = os.path.getsize(full)
            if size == 0 or size > max_bytes:
                continue
            if (exclude and exclude.search(rel)) or (data_exclude and size > data_bytes and data_exclude.search(rel)):
                continue
            try:
                with open(full, "rb") as fh:
                    raw = fh.read()
                if b"\x00" in raw[:4096]:
                    continue  # binario
                sha = git_sha(raw)
                if known.get(rel) == sha:
                    continue  # igual que la última vez que se revisó
                content = raw.decode("utf-8", errors="replace")
            except OSError:
                continue
            top = rel.split("/", 1)[0] if "/" in rel else ""
            by_dir.setdefault(top, []).append({"path": rel, "content": content, "sha": sha})
    parts = []
    for top in sorted(by_dir):
        current, size = [], 0
        for f in by_dir[top]:
            pieces = split_large(f["path"], f["content"], part_chars) if utf8_len(f["content"]) > part_chars else [f]
            for piece in pieces:
                piece["sha"] = f["sha"]
                piece_size = utf8_len(piece["content"])
                if current and (size + piece_size > part_chars or len(current) >= 150):
                    parts.append(current)
                    current, size = [], 0
                current.append(piece)
                size += piece_size
        if current:
            parts.append(current)
    return parts


def review_with_ai(job, target, commit):
    review = job.source.get("review") or {}
    if not target:
        raise RuntimeError("no hay código para revisar")
    parts = review_parts(target, review)
    limit = int(review.get("max_parts", 40))
    if len(parts) > limit:
        raise RuntimeError(f"el código son {len(parts)} partes y lo permitido es {limit}: elige menos carpetas en GestivaPro")
    job.log(f"Revisión con IA: {len(parts)} partes para entregar")
    for i, files in enumerate(parts, start=1):
        try:
            _, body = api("POST", f"/runner/trabajos/{job.id}/revision-ia", {"index": i, "total": len(parts), "files": files}, timeout=120)
        except urllib.error.HTTPError as exc:
            detail = exc.read().decode("utf-8", errors="replace")[:300]
            raise RuntimeError(f"GestivaPro rechazó la parte {i}: {detail}")
        if (body or {}).get("data", {}).get("stop"):
            raise Stopped()
        job.log(f"Parte {i} de {len(parts)} entregada")
    api("POST", f"/runner/trabajos/{job.id}/revision-ia/fin", {"parts": len(parts), "commit": commit})


# S47 (KIT-04): evidencia del «Avance del kit». Por cada historia, los archivos que citan su código (ENT-01) y los que
# tienen las palabras más específicas de sus criterios; se mandan solo los trozos alrededor de lo encontrado, con número
# de línea, hasta el tope de archivos y caracteres por historia. La IA la llama GestivaPro, no el runner.
def kit_files(target, max_bytes):
    files = {}
    for root, dirs, names in os.walk(target):
        dirs[:] = sorted(d for d in dirs if d != ".git")
        for name in sorted(names):
            full = os.path.join(root, name)
            rel = os.path.relpath(full, target).replace(os.sep, "/")
            if os.path.islink(full) or REVIEW_SKIP.search(rel):
                continue
            size = os.path.getsize(full)
            if size == 0 or size > max_bytes:
                continue
            try:
                with open(full, "rb") as fh:
                    raw = fh.read()
            except OSError:
                continue
            if b"\x00" in raw[:4096]:
                continue  # binario
            files[rel] = raw.decode("utf-8", errors="replace")
    return files


def kit_excerpt(content, patterns, limit):
    lines = content.split("\n")
    hits = [i for i, line in enumerate(lines) if any(p.search(line) for p in patterns)]
    keep = set()
    for h in hits[:20]:
        keep.update(range(max(0, h - 25), min(len(lines), h + 26)))
    if not keep:
        keep = set(range(min(len(lines), 120)))
    out, prev = [], -2
    for i in sorted(keep):
        if i != prev + 1 and out:
            out.append("…")
        out.append(f"{i + 1}: {lines[i]}")
        prev = i
    return "\n".join(out)[:limit]


def kit_evidence(job, target, commit):
    kit = job.source.get("kit") or {}
    stories = kit.get("stories") or []
    max_files = int(kit.get("max_files", 10))
    max_chars = int(kit.get("max_chars", 30000))
    per_post = int(kit.get("per_post", 10))
    if not target:
        raise RuntimeError("no hay código para revisar")
    files = kit_files(target, int(kit.get("max_file_bytes", 200000)))
    job.log(f"Avance del kit: {len(stories)} historias para buscar en {len(files)} archivos")

    def post(batch):
        try:
            _, body = api("POST", f"/runner/trabajos/{job.id}/kit-ia", {"stories": batch}, timeout=120)
        except urllib.error.HTTPError as exc:
            detail = exc.read().decode("utf-8", errors="replace")[:300]
            raise RuntimeError(f"GestivaPro rechazó la evidencia: {detail}")
        if (body or {}).get("data", {}).get("stop"):
            raise Stopped()

    batch, sent = [], 0
    for story in stories:
        code_re = re.compile(r"(?<![A-Za-z0-9])" + re.escape(str(story.get("code", ""))) + r"(?!\d)", re.I)
        terms = [str(t) for t in (story.get("terms") or []) if len(str(t)) >= 4][:12]
        term_res = [re.compile(re.escape(t), re.I) for t in terms]
        by_code = [p for p, c in files.items() if code_re.search(c)]
        scored = []
        if term_res:
            need = 2 if len(term_res) >= 3 else 1
            for p, c in files.items():
                if p in by_code:
                    continue
                n = sum(1 for r in term_res if r.search(c) or r.search(p))
                if n >= need:
                    scored.append((-n, p))
        chosen = [(p, "codigo") for p in by_code[:max_files]]
        chosen += [(p, "palabras") for _, p in sorted(scored)[: max(0, max_files - len(chosen))]]
        budget, out = max_chars, []
        per_file = max(2000, max_chars // max(1, len(chosen)))
        for p, source in chosen:
            if budget <= 0:
                break
            patterns = [code_re] + term_res if source == "codigo" else term_res
            text = kit_excerpt(files[p], patterns, min(per_file, budget))
            budget -= len(text)
            out.append({"path": p, "content": text, "source": source})
        batch.append({"item_id": story.get("item_id"), "files": out})
        if len(batch) >= per_post:
            post(batch)
            sent += len(batch)
            job.log(f"Evidencia de {sent} de {len(stories)} historias entregada")
            batch = []
    if batch:
        post(batch)
    api("POST", f"/runner/trabajos/{job.id}/kit-ia/fin", {"commit": commit})


SERVER_TEMPLATES = os.environ.get("NUCLEI_TEMPLATES_DIR", "/opt/nuclei-templates")
NUCLEI_KEEP = ("template-id", "matched-at", "host", "port", "type")


def scan_server(job, work):
    """D-SRV: puertos abiertos con naabu y servicios con vulnerabilidades conocidas con Nuclei. Un solo informe JSON
    («gestivapro_server») con los motores que terminaron bien, para que GestivaPro no cierre lo que no se revisó."""
    src = job.source
    host = src["host"].strip("[]")
    problem = public_target("https://" + (f"[{host}]" if ":" in host else host))
    if problem:
        raise RuntimeError(problem)
    rate = max(1, min(int(src.get("rate", 50)), 1000))
    completed, ports, findings = [], [], []
    files = []
    if "ssh_prueba" in job.engines:
        return [ssh_test(job, work, host, src.get("ssh") or {})]
    if "ssh" in job.engines:
        files += ssh_review(job, work, host, src.get("ssh") or {})
    if not {"naabu", "nuclei"} & set(job.engines):
        return files

    ports_out = os.path.join(work, "naabu.jsonl")
    naabu = ["naabu", "-host", host, "-scan-type", "c", "-rate", str(rate), "-json", "-o", ports_out, "-silent", "-duc"]
    naabu += ["-port", "-"] if src.get("ports") == "all" else ["-top-ports", "1000"]
    job.log(f"naabu: puertos de {host} ({'todos' if src.get('ports') == 'all' else 'los 1000 más comunes'}, {rate} por segundo)")
    if run(naabu, job, work):
        completed.append("naabu")
        if os.path.exists(ports_out):
            with open(ports_out, encoding="utf-8", errors="replace") as fh:
                for line in fh:
                    try:
                        port = int(json.loads(line).get("port"))
                    except (ValueError, TypeError, AttributeError):
                        continue
                    if 0 < port < 65536 and port not in ports:
                        ports.append(port)
        job.log(f"naabu: {len(ports)} puerto(s) abierto(s)")

    targets = os.path.join(work, "objetivos.txt")
    with open(targets, "w") as fh:
        fh.write("\n".join([host] + [f"{host}:{p}" for p in sorted(ports)]) + "\n")
    nuclei_out = os.path.join(work, "nuclei.jsonl")
    nuclei = ["nuclei", "-l", targets, "-jsonl", "-o", nuclei_out, "-rl", str(rate), "-severity", "low,medium,high,critical",
              "-etags", ",".join(src.get("exclude_tags") or ["dos"]), "-ud", SERVER_TEMPLATES, "-duc", "-ni", "-nc", "-silent", "-timeout", "10"]
    job.log(f"Nuclei: revisión {src.get('intensity', 'suave')} de {len(ports) or 'los'} servicio(s)")
    if run(nuclei, job, work):
        completed.append("nuclei")
        if os.path.exists(nuclei_out):
            with open(nuclei_out, encoding="utf-8", errors="replace") as fh:
                for line in fh:
                    try:
                        item = json.loads(line)
                    except ValueError:
                        continue
                    info = item.get("info") or {}
                    kept = {k: item[k] for k in NUCLEI_KEEP if k in item}
                    kept["info"] = {k: info[k] for k in ("name", "severity", "description", "remediation", "classification") if k in info}
                    findings.append(kept)
                    if len(findings) >= 2000:
                        break
        job.log(f"Nuclei: {len(findings)} resultado(s)")

    if not completed:
        return files
    report = os.path.join(work, "servidor.json")
    with open(report, "w", encoding="utf-8") as fh:
        json.dump({"gestivapro_server": {"host": host, "intensity": src.get("intensity", "suave"), "completed": completed,
                                         "ports": [{"port": p, "protocol": "tcp"} for p in sorted(ports)], "nuclei": findings}}, fh)
    return files + [report]


# D-SSH ----------------------------------------------------------------------------------------------------------------
LYNIS_TGZ = os.environ.get("LYNIS_TGZ", "/opt/lynis.tgz")
TRIVY_CACHE = os.environ.get("TRIVY_CACHE_DIR", "/home/runner/.cache/trivy")
KEY_ORDER = ("ssh-ed25519", "ecdsa-sha2-nistp256", "ecdsa-sha2-nistp384", "ecdsa-sha2-nistp521", "ssh-rsa")
# Archivos que dicen qué sistema y qué paquetes tiene el servidor (Debian/Ubuntu, Red Hat y familia, Alpine).
PACKAGE_FILES = ("etc/os-release", "usr/lib/os-release", "etc/debian_version", "etc/redhat-release", "etc/alpine-release", "etc/lsb-release",
                 "etc/centos-release", "etc/rocky-release", "etc/almalinux-release", "etc/oracle-release", "etc/system-release", "etc/fedora-release",
                 "var/lib/dpkg/status", "var/lib/dpkg/status.d", "var/lib/rpm", "usr/lib/sysimage/rpm", "lib/apk/db/installed")


def known_host(host, port, key):
    name = host if int(port) == 22 else f"[{host}]:{port}"
    return f"{name} {key}\n"


def ssh_base(job, work, host, ssh, known_hosts_line):
    """Comando ssh con la llave de host fija: si el servidor presenta otra, ssh se niega a conectar."""
    kh = os.path.join(work, "known_hosts")
    with open(kh, "w") as fh:
        fh.write(known_hosts_line)
    port = str(int(ssh.get("port") or 22))
    opts = ["-p", port, "-o", "StrictHostKeyChecking=yes", "-o", f"UserKnownHostsFile={kh}", "-o", "GlobalKnownHostsFile=/dev/null",
            "-o", "ConnectTimeout=15", "-o", "ServerAliveInterval=15", "-o", "LogLevel=ERROR", "-o", "ForwardAgent=no", "-o", "ForwardX11=no"]
    env = {}
    if ssh.get("method") == "llave":
        key = os.path.join(work, "llave")
        fd = os.open(key, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "w") as fh:
            fh.write(ssh.get("private_key") or "")
        cmd = ["ssh", "-i", key, "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes", "-o", "PasswordAuthentication=no"] + opts
    else:
        env["SSHPASS"] = ssh.get("password") or ""  # por variable, nunca en la línea de comandos
        cmd = ["sshpass", "-e", "ssh", "-o", "PubkeyAuthentication=no", "-o", "PreferredAuthentications=password,keyboard-interactive",
               "-o", "NumberOfPasswordPrompts=1"] + opts
    return cmd + ["--", f"{ssh.get('user')}@{host}"], env


def scan_host_keys(job, work, host, port):
    """Las llaves de host que presenta el servidor, de la más segura a la menos."""
    if not run(["ssh-keyscan", "-T", "10", "-p", str(int(port)), "-t", "ed25519,ecdsa,rsa", host], job, work):
        return []
    keys = []
    for line in job.last_output.splitlines():
        parts = line.split()
        if len(parts) >= 3 and not line.startswith("#") and parts[1] in KEY_ORDER:
            keys.append(f"{parts[1]} {parts[2]}")
    return sorted(set(keys), key=lambda k: KEY_ORDER.index(k.split()[0]))


def ssh_test(job, work, host, ssh):
    """D-SSH-3 · Prueba de conexión: anota la llave de host, entra y dice quién es y qué sistema tiene. Nada más."""
    port = int(ssh.get("port") or 22)
    pinned = ssh.get("host_key")
    report = {"host_key": None, "connected": False, "user": None, "os": None, "error": None}
    keys = scan_host_keys(job, work, host, port)
    if not keys:
        report["error"] = "el servidor no respondió por SSH en el puerto %d" % port
    else:
        report["host_key"] = pinned if pinned in keys else keys[0]
        if pinned and pinned not in keys:
            report["error"] = "la huella del servidor cambió: no se entra hasta que una persona confirme la nueva"
            job.log("La llave de host no es la confirmada: no se intenta entrar.")
        else:
            cmd, env = ssh_base(job, work, host, ssh, known_host(host, port, report["host_key"]))
            if run(cmd + ["id -un; uname -sr; . /etc/os-release 2>/dev/null && echo \"$PRETTY_NAME\""], job, work, env=env):
                lines = [l.strip() for l in job.last_output.splitlines() if l.strip()]
                report.update({"connected": True, "user": lines[0] if lines else None, "os": " · ".join(lines[1:3]) or None})
                if report["user"] == "root":
                    report["error"] = "entró como root: crea el usuario gestivapro y usa ese"
            else:
                report["error"] = "no se pudo entrar con ese usuario y esa llave o contraseña"
    out = os.path.join(work, "ssh-prueba.json")
    with open(out, "w", encoding="utf-8") as fh:
        json.dump({"gestivapro_ssh_test": report}, fh)
    return out


def ssh_review(job, work, host, ssh):
    """D-SSH-4 · Revisión desde dentro: Lynis sin privilegios (se copia y se borra) y la lista de paquetes, que Trivy
    revisa aquí. Solo contra la llave de host confirmada."""
    pinned = ssh.get("host_key")
    if not pinned:
        job.log("No hay huella confirmada: no se revisa por SSH.")
        return []
    port = int(ssh.get("port") or 22)
    cmd, env = ssh_base(job, work, host, ssh, known_host(host, port, pinned))
    folder = f".gestivapro-{int(job.id)}"
    remote = f'"$HOME/{folder}"'
    files = []
    if not run(cmd + [f"umask 077; rm -rf {remote} && mkdir {remote}"], job, work, env=env):
        job.log("No se pudo entrar por SSH (¿cambió el acceso o la huella?).")
        return []
    try:
        if os.path.exists(LYNIS_TGZ) and run(cmd + [f"cat > {remote}/lynis.tgz"], job, work, env=env, stdin_path=LYNIS_TGZ):
            run(cmd + [f"cd {remote} && tar -xzf lynis.tgz && cd lynis && sh ./lynis audit system --quick --no-colors --quiet --pentest "
                       f"--report-file {remote}/lynis-report.dat --logfile {remote}/lynis.log >/dev/null 2>&1; test -s {remote}/lynis-report.dat"],
                job, work, env=env)
            report = os.path.join(work, "lynis-report.dat")
            if run(cmd + [f"cat {remote}/lynis-report.dat"], job, work, env=env, stdout_path=report) and os.path.getsize(report) > 0:
                files.append(report)
        listing = " ".join(PACKAGE_FILES)
        packages = os.path.join(work, "paquetes.tgz")
        if run(cmd + [f"cd / && for f in {listing}; do [ -e \"$f\" ] && echo \"$f\"; done > {remote}/lista && tar -czf - -T {remote}/lista 2>/dev/null"],
               job, work, env=env, stdout_path=packages) and os.path.getsize(packages) > 0:
            root = os.path.join(work, "raiz")
            os.makedirs(root)
            with tarfile.open(packages, "r:gz") as tar:
                for member in tar:
                    try:
                        tar.extract(member, root, filter="data")  # sin rutas que salgan de la carpeta ni enlaces peligrosos
                    except (tarfile.FilterError, OSError) as exc:
                        job.log(f"Se omitió {member.name[:120]}: {type(exc).__name__}")
            out = os.path.join(work, "trivy-servidor.json")
            # La carpeta se llama siempre «raiz» para que cada paquete tenga la misma huella en cada revisión.
            if run(["trivy", "rootfs", "--quiet", "--scanners", "vuln", "--cache-dir", TRIVY_CACHE, "--format", "json", "--output", out, "raiz"], job, work):
                files.append(out)
    finally:
        run(cmd + [f"rm -rf {remote}"], job, work, env=env)
    return files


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
        elif kind == "llm":
            files, commit = scan_llm(job, work), None
        elif kind == "servidor":
            files, commit = scan_server(job, work), None
        elif KIND == "dast":
            files, commit = scan_web(job, work), None
        elif "kit_ia" in job.engines:
            target, commit = prepare(job, work, config)
            kit_evidence(job, target, commit)
            job.flush()
            print(f"[trabajo {job.id}] evidencia del kit entregada", flush=True)
            return
        elif "revision_ia" in job.engines:
            target, commit = prepare(job, work, config)
            review_with_ai(job, target, commit)
            job.flush()
            print(f"[trabajo {job.id}] revisión con IA entregada", flush=True)
            return
        else:
            target, commit = prepare(job, work, config)
            files = scan_code(job, work, target, config)
        job.flush()
        status = "ok" if files else "fallo"
        send_files(job.id, status, files, error=None if files else "ningún motor produjo resultados", commit=commit)
        print(f"[trabajo {job.id}] enviado ({len(files)} archivos)", flush=True)
    except Stopped:
        job.log("Escaneo detenido a pedido.")
        job.flush()
        print(f"[trabajo {job.id}] detenido", flush=True)
    except Exception as exc:  # cualquier error se informa y el runner sigue
        job.log(f"Error: {exc}")
        job.flush()
        try:
            send_files(job.id, "fallo", [], error=str(exc))
        except Exception:
            pass
    finally:
        shutil.rmtree(work, ignore_errors=True)


def test_rule():
    """S34b (RN-211): prueba una regla propia pendiente con sus casos: debe detectar cada positivo y ningún negativo."""
    status, payload = api("POST", "/runner/prueba-regla")
    if status != 200 or not payload:
        return False
    rule = payload["data"]
    work = tempfile.mkdtemp(prefix="tfa-regla-")
    pos, neg, error = [], [], None
    try:
        rules_path = os.path.join(work, "regla.yml")
        with open(rules_path, "w", encoding="utf-8") as fh:
            fh.write(rule["body"])
        src = os.path.join(work, "casos")
        os.makedirs(src)
        ext = rule.get("extension") or "txt"
        for kind, cases in (("positivo", rule["positive"]), ("negativo", rule["negative"])):
            for i, code in enumerate(cases, start=1):
                with open(os.path.join(src, f"{kind}_{i}.{ext}"), "w", encoding="utf-8") as fh:
                    fh.write(code)
        os.makedirs("/tmp/.opengrep", exist_ok=True)
        proc = subprocess.run(["opengrep", "scan", "--config", rules_path, "--json", "--quiet", "--disable-version-check", "--no-git-ignore", src], capture_output=True, text=True, timeout=300)
        if proc.returncode not in (0, 1):
            error = (proc.stderr or proc.stdout or "")[-800:]
        else:
            for r in json.loads(proc.stdout or "{}").get("results", []):
                m = re.search(r"(positivo|negativo)_(\d+)\.", r.get("path", ""))
                if m:
                    (pos if m.group(1) == "positivo" else neg).append(int(m.group(2)))
    except Exception as exc:  # cualquier error se informa como fallo de la prueba
        error = str(exc)[:800]
    finally:
        shutil.rmtree(work, ignore_errors=True)
    api("POST", f"/runner/prueba-regla/{rule['id']}", {"positive_hits": sorted(set(pos)), "negative_hits": sorted(set(neg)), "error": error})
    print(f"[regla {rule['id']}] probada", flush=True)
    return True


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
            if KIND == "codigo" and test_rule():
                continue
            if KIND == "dast" and test_login():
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
