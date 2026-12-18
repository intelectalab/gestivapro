<?php

namespace App\Support\Ai;

use App\Models\AiReviewedFile;
use App\Models\SecAsset;

/**
 * D-GRA-2, D-GRA-4 y D-GRA-5 · Qué archivos entran en una revisión del código y en partes de qué tamaño.
 *  - Solo código importante (de fábrica): fuera pruebas, traducciones, documentos, estilos, datos y generados.
 *  - Partes grandes (180 KB en vez de 60 KB): menos consultas y más contexto junto.
 *  - Solo lo que cambió: fuera los archivos iguales a la última versión que revisó la IA con el mismo enfoque.
 * El runner aplica estas mismas reglas al código clonado (runnerRules).
 */
class ReviewScope
{
    public const PART_CHARS = 60_000;

    public const LARGE_PART_CHARS = 180_000;

    /** JSON, XML y YAML más grandes que esto son datos, no configuración. */
    public const DATA_BYTES = 20_000;

    /** Lo que se deja fuera de fábrica. Las mismas expresiones corren en el runner (Python). */
    public const SECONDARY = [
        'pruebas' => '(^|/)(tests?|__tests__|__mocks__|mocks?|e2e|cypress|playwright|fixtures?|factories|golden|snapshots|__snapshots__)/|\.(test|spec|stories)\.[a-z]+$|\.snap$',
        'traducciones' => '(^|/)(lang|locales?|i18n|translations)/.*\.(php|json|ya?ml|po|properties)$|(^|/)messages/[^/]*\.json$',
        'documentos' => '\.(md|mdx|rst|txt)$',
        'estilos' => '\.(css|scss|sass|less)$',
        'generados' => '\.d\.ts$|\.(generated|gen)\.[a-z]+$|(^|/)generated/',
        'datos' => '\.(csv|tsv|svg|jsonl|ndjson|geojson)$',
    ];

    private const BIG_DATA = '\.(json|xml|ya?ml)$';

    private function __construct(
        public readonly bool $allFiles,
        public readonly bool $large,
        public readonly bool $changedOnly,
        public readonly bool $economic,
        public readonly bool $whole,
        public readonly string $focus,
    ) {}

    /** @param  array<string, mixed>  $scope */
    public static function from(array $scope): self
    {
        $flag = fn (string $key): bool => filter_var($scope[$key] ?? false, FILTER_VALIDATE_BOOLEAN);

        return new self($flag('all_files'), $flag('large'), $flag('changed_only'), $flag('economic'), $flag('whole'), ($scope['focus'] ?? 'codigo') === 'pantallas' ? 'pantallas' : 'codigo');
    }

    /** @return array<string, bool> */
    public function toArray(): array
    {
        return ['all_files' => $this->allFiles, 'large' => $this->large, 'changed_only' => $this->changedOnly, 'economic' => $this->economic, 'whole' => $this->whole];
    }

    public function partChars(): int
    {
        return $this->large ? self::LARGE_PART_CHARS : self::PART_CHARS;
    }

    /** Por qué un archivo queda fuera («pruebas», «traducciones»…) o null si entra. */
    public function secondary(string $path, int $size): ?string
    {
        $rules = $this->excluded();
        foreach ($rules as $kind => $regex) {
            if (preg_match('#'.$regex.'#i', $path)) {
                return $kind;
            }
        }

        return $rules !== [] && $size > self::DATA_BYTES && preg_match('#'.self::BIG_DATA.'#i', $path) ? 'datos' : null;
    }

    /** @return array<string, string> ruta => huella de la última versión revisada con este enfoque */
    public function known(SecAsset $asset): array
    {
        return $asset->kind === 'repo' ? AiReviewedFile::where('asset_id', $asset->id)->where('focus', $this->focus)->pluck('sha', 'path')->all() : [];
    }

    /**
     * Lo que el runner necesita para elegir los mismos archivos.
     *
     * @return array<string, mixed>
     */
    public function runnerRules(SecAsset $asset): array
    {
        $rules = $this->excluded();

        return [
            'part_chars' => $this->partChars(),
            'exclude' => $rules !== [] ? implode('|', array_map(fn (string $r): string => "(?:{$r})", array_values($rules))) : null,
            'data_exclude' => $rules !== [] ? self::BIG_DATA : null,
            'data_bytes' => self::DATA_BYTES,
            'known' => $this->changedOnly ? (object) $this->known($asset) : null,
        ];
    }

    /** @return array<string, string> en «Pantallas» los estilos y las traducciones sí importan */
    private function excluded(): array
    {
        if ($this->allFiles) {
            return [];
        }

        return $this->focus === 'pantallas' ? array_diff_key(self::SECONDARY, ['estilos' => true, 'traducciones' => true]) : self::SECONDARY;
    }
}
