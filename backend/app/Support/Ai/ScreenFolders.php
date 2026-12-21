<?php

namespace App\Support\Ai;

/**
 * D-CIB-4 · Encuentra las carpetas con pantallas mirando qué archivos tienen, no solo su nombre: así sirve para
 * frontend/, apps/web, rmd-app/src o resources/ de Laravel. Baja por las carpetas hasta dar con las que tienen pantallas y
 * casi nada del servidor.
 */
class ScreenFolders
{
    private const UI = '#\.(tsx|jsx|vue|svelte|astro|blade\.php|twig|html?|dart)$#i';

    /** Código del servidor: otros lenguajes, piezas típicas de NestJS y carpetas api/ o backend/ de primer orden. */
    private const SERVER = '#(?<!\.blade)\.(php|py|java|go|rb|cs|rs|kt|sql|prisma)$|\.(controller|service|module|entity|guard|dto|repository)\.[jt]s$|^((apps|packages|services|modules)/)?(api|server|backend|servidor)/#i';

    /** Prototipos, documentos y ejemplos no son las pantallas del producto. */
    private const NOT_PRODUCT = '#(^|/)(docs?|documentacion|prototip[^/]*|prototype[^/]*|mockups?|examples?|ejemplos?|\.storybook)/#i';

    private const MIN_FILES = 3;

    /** Parte máxima de código del servidor en una carpeta de pantallas. */
    private const MAX_SERVER = 0.1;

    private const DEPTH = 4;

    /**
     * @param  list<array{path: string, size: int}>  $files  los que se revisarían
     * @return list<string>
     */
    public static function detect(array $files): array
    {
        $tree = [];
        foreach ($files as $f) {
            if (preg_match(self::NOT_PRODUCT, $f['path'])) {
                continue;
            }
            $dirs = explode('/', $f['path']);
            array_pop($dirs);
            $ui = preg_match(self::UI, $f['path']) ? 1 : 0;
            $server = preg_match(self::SERVER, $f['path']) ? $f['size'] : 0;
            for ($depth = 1; $depth <= min(count($dirs), self::DEPTH); $depth++) {
                $dir = implode('/', array_slice($dirs, 0, $depth));
                $tree[$dir] ??= ['ui' => 0, 'size' => 0, 'server' => 0];
                $tree[$dir]['ui'] += $ui;
                $tree[$dir]['size'] += $f['size'];
                $tree[$dir]['server'] += $server;
            }
        }
        $out = [];
        foreach (array_keys($tree) as $dir) {
            if (! str_contains((string) $dir, '/')) {
                array_push($out, ...self::pick((string) $dir, $tree));
            }
        }
        usort($out, fn (string $a, string $b) => $tree[$b]['size'] <=> $tree[$a]['size']);

        return array_slice($out, 0, 30);
    }

    /**
     * @param  array<string, array{ui: int, size: int, server: int}>  $tree
     * @return list<string>
     */
    private static function pick(string $dir, array $tree): array
    {
        $node = $tree[$dir];
        if ($node['ui'] < self::MIN_FILES) {
            return [];
        }
        // Las pantallas de «rmd-app» están en «rmd-app/src»: lo demás (public, configuración) no hace falta.
        $src = $dir.'/src';
        if (isset($tree[$src]) && $tree[$src]['ui'] >= 0.9 * $node['ui']) {
            return self::pick($src, $tree);
        }
        if ($node['server'] <= self::MAX_SERVER * max(1, $node['size']) || substr_count($dir, '/') + 1 >= self::DEPTH) {
            return [$dir];
        }
        $out = [];
        foreach (array_keys($tree) as $child) {
            if (str_starts_with((string) $child, $dir.'/') && substr_count((string) $child, '/') === substr_count($dir, '/') + 1) {
                array_push($out, ...self::pick((string) $child, $tree));
            }
        }

        return $out;
    }
}
