<?php

namespace App\Support\Code;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Lectura del repositorio en la API de GitHub con el token del proyecto. Solo se piden datos
 * (commits, PR, ejecuciones, releases, despliegues), nunca el contenido de los archivos.
 * La única escritura es crear una rama, y solo si el proyecto lo activó.
 * S50 (COR-01, RN-234): para una corrección con IA también sube archivos a una rama gestiva/correccion-… y abre su pull
 * request. Nunca escribe en la rama principal: putFile rechaza cualquier rama que no empiece con ese prefijo.
 */
class GitHubClient
{
    private const PER_PAGE = 100;

    public function __construct(private readonly string $token, private readonly string $owner, private readonly string $repo) {}

    /** @return array<string, mixed> */
    public function repository(): array
    {
        return $this->get('');
    }

    /** @return list<array<string, mixed>> */
    public function commits(string $branch, string $sinceIso, int $max): array
    {
        return $this->pages('/commits', ['sha' => $branch, 'since' => $sinceIso], $max);
    }

    /** @return list<array<string, mixed>> */
    public function pullRequests(int $max): array
    {
        return $this->pages('/pulls', ['state' => 'all', 'sort' => 'updated', 'direction' => 'desc'], $max);
    }

    /** @return array<string, mixed> */
    public function pullRequest(int $number): array
    {
        return $this->get("/pulls/{$number}");
    }

    /** @return list<array<string, mixed>> */
    public function reviews(int $number): array
    {
        return $this->pages("/pulls/{$number}/reviews", [], 100);
    }

    /** S30 (SUP-02, PRU-04): archivos que cambia un PR, con su parche (necesita «Contents: read»). */
    public function pullFiles(int $number): array
    {
        return $this->pages("/pulls/{$number}/files", [], 300);
    }

    /** S28 (ENT-01): autores de los commits de un PR (para que nadie apruebe su propio cambio). */
    public function pullCommits(int $number): array
    {
        return $this->pages("/pulls/{$number}/commits", [], 250);
    }

    /**
     * S28 (ENT-02): protección de una rama. Devuelve el código HTTP (200, 404 sin protección, 403 sin permiso)
     * y los datos, sin lanzar error, para que el control diga qué pasó.
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function branchProtection(string $branch): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->url('/branches/'.rawurlencode($branch).'/protection')));

        return ['status' => $response->status(), 'data' => (array) $response->json()];
    }

    /** @return list<array<string, mixed>> */
    public function workflowRuns(int $max): array
    {
        return array_slice($this->get('/actions/runs', ['per_page' => min($max, self::PER_PAGE)])['workflow_runs'] ?? [], 0, $max);
    }

    /** @return list<string> nombres de los trabajos de una ejecución */
    public function runJobs(int $runId): array
    {
        return array_values(array_map(fn (array $job) => (string) $job['name'], $this->get("/actions/runs/{$runId}/jobs")['jobs'] ?? []));
    }

    /** @return list<array<string, mixed>> */
    public function releases(int $max): array
    {
        return $this->pages('/releases', [], $max);
    }

    /** @return list<array<string, mixed>> */
    public function deployments(int $max): array
    {
        return $this->pages('/deployments', [], $max);
    }

    /** @return list<array<string, mixed>> */
    public function deploymentStatuses(int $deploymentId): array
    {
        return $this->pages("/deployments/{$deploymentId}/statuses", [], 10);
    }

    /**
     * S37 (B): archivos cambiados de un commit (con su parche), para los commits vinculados sin pull request.
     *
     * @return list<array<string, mixed>>
     */
    public function commitFiles(string $sha): array
    {
        return array_values((array) ($this->get('/commits/'.rawurlencode($sha))['files'] ?? []));
    }

    /**
     * S37 (A): lista de archivos del repositorio con su tamaño, para estimar la revisión completa sin clonarlo.
     *
     * @return array{files: list<array{path: string, size: int}>, truncated: bool}
     */
    public function tree(string $ref): array
    {
        $data = $this->get('/git/trees/'.rawurlencode($ref), ['recursive' => 1]);
        $files = [];
        foreach ((array) ($data['tree'] ?? []) as $entry) {
            if (($entry['type'] ?? '') === 'blob') {
                $files[] = ['path' => (string) $entry['path'], 'size' => (int) ($entry['size'] ?? 0), 'sha' => isset($entry['sha']) ? (string) $entry['sha'] : null];
            }
        }

        return ['files' => $files, 'truncated' => (bool) ($data['truncated'] ?? false)];
    }

    /** S40: contenido de un archivo del repositorio (null si no existe). Solo nombres fijos de GestivaPro, nunca rutas del usuario. */
    public function file(string $path, string $ref): ?string
    {
        try {
            $data = $this->get('/contents/'.implode('/', array_map('rawurlencode', explode('/', $path))), ['ref' => $ref]);
        } catch (GitHubException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
        if (($data['type'] ?? '') !== 'file' || ($data['encoding'] ?? '') !== 'base64' || (int) ($data['size'] ?? 0) > 200_000) {
            return null;
        }
        $content = base64_decode((string) ($data['content'] ?? ''), true);

        return $content === false ? null : $content;
    }

    /** Crea la rama desde la principal. Devuelve false si ya existía. */
    public function createBranch(string $branch, string $from): bool
    {
        $base = $this->get('/git/ref/heads/'.rawurlencode($from));
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->url('/git/refs'), ['ref' => "refs/heads/{$branch}", 'sha' => $base['object']['sha'] ?? '']));
        if ($response->status() === 422) {
            return false;
        }
        $this->ensureOk($response);

        return true;
    }

    /** S50 (COR-01) · Prefijo de las únicas ramas en las que GestivaPro escribe archivos. */
    public const FIX_BRANCH_PREFIX = 'gestiva/correccion-';

    /**
     * S50 · Archivo con su huella (sha), para poder reemplazarlo. null si no existe o no es texto.
     *
     * @return array{content: string, sha: string, size: int}|null
     */
    public function fileWithSha(string $path, string $ref, int $maxBytes): ?array
    {
        try {
            $data = $this->get('/contents/'.implode('/', array_map('rawurlencode', explode('/', $path))), ['ref' => $ref]);
        } catch (GitHubException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
        $size = (int) ($data['size'] ?? 0);
        if (($data['type'] ?? '') !== 'file' || ($data['encoding'] ?? '') !== 'base64' || $size > $maxBytes) {
            return null;
        }
        $content = base64_decode((string) ($data['content'] ?? ''), true);

        return $content === false ? null : ['content' => $content, 'sha' => (string) ($data['sha'] ?? ''), 'size' => $size];
    }

    /** S50 · Sube (crea o reemplaza) un archivo en una rama de corrección. */
    public function putFile(string $path, string $content, string $branch, string $message, ?string $sha): void
    {
        if (! str_starts_with($branch, self::FIX_BRANCH_PREFIX)) {
            throw new GitHubException('GestivaPro solo escribe archivos en ramas '.self::FIX_BRANCH_PREFIX.'…', 422);
        }
        $body = ['message' => $message, 'content' => base64_encode($content), 'branch' => $branch] + ($sha ? ['sha' => $sha] : []);
        $response = $this->send(fn (PendingRequest $http) => $http->put($this->url('/contents/'.implode('/', array_map('rawurlencode', explode('/', $path)))), $body));
        $this->ensureOk($response);
    }

    /**
     * S50 · Abre el pull request de una rama de corrección hacia la principal.
     *
     * @return array{number: int, url: string}
     */
    public function createPullRequest(string $head, string $base, string $title, string $body): array
    {
        if (! str_starts_with($head, self::FIX_BRANCH_PREFIX)) {
            throw new GitHubException('GestivaPro solo abre pull requests de ramas '.self::FIX_BRANCH_PREFIX.'…', 422);
        }
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->url('/pulls'), ['title' => $title, 'head' => $head, 'base' => $base, 'body' => $body, 'maintainer_can_modify' => true]));
        $this->ensureOk($response);

        return ['number' => (int) $response->json('number'), 'url' => (string) $response->json('html_url')];
    }

    /** S50 · Borra una rama de corrección que quedó a medias (nunca otra). */
    public function deleteBranch(string $branch): void
    {
        if (! str_starts_with($branch, self::FIX_BRANCH_PREFIX)) {
            throw new GitHubException('GestivaPro solo borra ramas '.self::FIX_BRANCH_PREFIX.'…', 422);
        }
        $response = $this->send(fn (PendingRequest $http) => $http->delete($this->url('/git/refs/heads/'.implode('/', array_map('rawurlencode', explode('/', $branch))))));
        $this->ensureOk($response);
    }

    /** S50 · Pone etiquetas a un pull request (si falla, la corrección sigue: la etiqueta no es indispensable). */
    public function addLabels(int $number, array $labels): void
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->url("/issues/{$number}/labels"), ['labels' => array_values($labels)]));
        $this->ensureOk($response);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->url($path), $query));
        $this->ensureOk($response);

        return (array) $response->json();
    }

    /**
     * Recorre páginas hasta juntar $max elementos.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(string $path, array $query, int $max): array
    {
        $items = [];
        for ($page = 1; count($items) < $max && $page <= 10; $page++) {
            $batch = $this->get($path, $query + ['per_page' => self::PER_PAGE, 'page' => $page]);
            $items = array_merge($items, array_values($batch));
            if (count($batch) < self::PER_PAGE) {
                break;
            }
        }

        return array_slice($items, 0, $max);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.github.api'), '/').'/repos/'.rawurlencode($this->owner).'/'.rawurlencode($this->repo).$path;
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call): Response
    {
        $http = Http::withToken($this->token)
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'GestivaPro'])
            ->withOptions(['allow_redirects' => false])
            ->timeout(15)
            ->connectTimeout(5);

        try {
            return $call($http);
        } catch (ConnectionException) {
            throw new GitHubException('No hay conexión con GitHub. Se volverá a intentar en la próxima sincronización.', 503);
        }
    }

    private function ensureOk(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $rateLimited = in_array($response->status(), [403, 429], true) && ($response->status() === 429 || $response->header('X-RateLimit-Remaining') === '0');

        throw new GitHubException(match (true) {
            $response->status() === 401 => 'GitHub no aceptó el token: puede que haya vencido o que lo hayan revocado.',
            $response->status() === 403 && $response->header('X-RateLimit-Remaining') === '0' => 'GitHub pidió esperar (límite de consultas). Se volverá a intentar más tarde.',
            $response->status() === 403 => 'El token no tiene permiso para leer esto en el repositorio.',
            $response->status() === 404 => 'No encontramos el repositorio o el token no tiene acceso a él.',
            default => "GitHub respondió con un error ({$response->status()}).",
        }, $rateLimited ? 429 : $response->status());
    }
}
