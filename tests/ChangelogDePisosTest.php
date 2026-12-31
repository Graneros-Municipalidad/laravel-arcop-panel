<?php

declare(strict_types=1);

/**
 * El CHANGELOG es el contrato con quien instala el paquete.
 *
 * Un piso de dependencias que sube sin quedar escrito en el CHANGELOG rompe al
 * consumidor en silencio: su `composer update` falla con un conflicto de versión
 * que el paquete nunca le explicó. Y al revés: un CHANGELOG que sigue anunciando
 * un piso viejo hace creer a quien lo lee que el aviso está cerrado por una vía
 * que ya no existe.
 *
 * Este test ata las dos cosas:
 *   - si `composer.json` declara un piso en `conflict`, el CHANGELOG dice cuál es;
 *   - si el CHANGELOG anuncia un suelo de Filament, es el que el paquete impone.
 *
 * Solo mira la sección de la próxima versión (`[Sin publicar]` o `[No publicado]`):
 * lo ya publicado describe versiones que ya no se pueden cambiar.
 */
$composer = json_decode(
    (string) file_get_contents(__DIR__.'/../composer.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);

/**
 * El texto de la sección de la próxima versión.
 *
 * Acepta las dos formas que usa la casa: con corchetes (`## [Sin publicar]`) y sin
 * ellos (`## Sin publicar`).
 */
function seccionSinPublicar(string $changelog): string
{
    if (preg_match('/^## \[?(Sin publicar|No publicado)\]?[^\n]*\n(.*?)(?=^## |\z)/msu', $changelog, $m) !== 1) {
        return '';
    }

    return $m[2];
}

/**
 * El mínimo que impone una restricción de `conflict` (`<4.0.7` -> `4.0.7`).
 *
 * Para un rango como `>=5.0 <5.12.5` el número que hay que documentar es el
 * techo: es la versión con el arreglo, y la que el adoptante tiene que instalar.
 */
function minimoDe(string $restriccion): ?string
{
    return preg_match('/<\s*v?([0-9]+(?:\.[0-9]+)*)/', $restriccion, $m) === 1 ? $m[1] : null;
}

/**
 * El suelo de un rango de versión (`^5.12.5` -> `5.12.5`).
 */
function sueloDe(string $rango): ?string
{
    return preg_match('/(?:\^|~|>=)?\s*v?([0-9]+(?:\.[0-9]+)*)/', $rango, $m) === 1 ? $m[1] : null;
}

/**
 * El suelo que el paquete impone de verdad para Filament: el más alto entre el
 * piso que declara y el que impone el `conflict`.
 *
 * El `require-dev` de una dependencia nunca se instala en el sistema que la usa:
 * Composer instala el `require` del paquete y el `require-dev` del proyecto raíz.
 * Por eso el suelo que ve quien instala este paquete es el del `conflict`, y
 * anunciar el del `require-dev` sería anunciar un suelo que el paquete no
 * sostiene.
 */
function sueloEfectivoDeFilament(array $composer): ?string
{
    $suelos = [];

    foreach (['require', 'require-dev'] as $seccion) {
        $rango = $composer[$seccion]['filament/filament'] ?? null;

        if (! is_string($rango)) {
            continue;
        }

        $suelo = sueloDe($rango);

        if ($suelo !== null) {
            $suelos[] = $suelo;
        }
    }

    $restriccion = $composer['conflict']['filament/filament'] ?? null;

    if (is_string($restriccion)) {
        $minimo = minimoDe($restriccion);

        if ($minimo !== null) {
            $suelos[] = $minimo;
        }
    }

    if ($suelos === []) {
        return null;
    }

    usort($suelos, 'version_compare');

    return end($suelos);
}

/**
 * Los suelos con `^` que anuncia una línea del CHANGELOG (`^5.10` -> `5.10`).
 *
 * @return list<string>
 */
function suelosAnunciados(string $linea): array
{
    preg_match_all('/\^v?([0-9]+(?:\.[0-9]+)*)/', $linea, $m);

    return $m[1];
}

/**
 * Las versiones sin caret que una línea presenta como suelo (`5.10`).
 *
 * Solo se capturan las menciones que una palabra de suelo introduce («piso»,
 * «suelo», «mínimo», «versión», «en», «con»): abrirlo a cualquier versión entre
 * backticks daría falsos rojos con «(`>=5.0 <5.12.5`)» o con las versiones
 * de PHP, que no son promesas de mínimo.
 *
 * @return list<string>
 */
function suelosAnunciadosSinCaret(string $linea): array
{
    preg_match_all(
        '/(?:\bpiso|\bsuelo|\bm[ií]nimo|\bversi[oó]n|\ben|\bcon)\s+`\^?v?([0-9]+(?:\.[0-9]+)*)`/u',
        $linea,
        $m,
    );

    return $m[1];
}

/**
 * Si una línea habla del piso de Filament.
 *
 * Una línea sobre `filament-shield` no habla del piso de Filament: sin esta
 * excepción, la primera entrada del CHANGELOG que mencione Shield rompería la
 * prueba con un suelo que no es el suyo.
 */
function hablaDeFilament(string $linea): bool
{
    $linea = strtolower($linea);

    if (! str_contains($linea, 'filament')) {
        return false;
    }

    if (str_contains($linea, 'filament/filament')) {
        return true;
    }

    return ! str_contains($linea, 'filament-shield');
}

it('tiene una sección de próxima versión en el CHANGELOG', function () {
    $changelog = (string) file_get_contents(__DIR__.'/../CHANGELOG.md');

    expect(seccionSinPublicar($changelog))->not->toBe('');
});

it('documenta en el CHANGELOG cada piso de seguridad declarado en conflict', function () use ($composer) {
    $sinPublicar = seccionSinPublicar((string) file_get_contents(__DIR__.'/../CHANGELOG.md'));
    $conflict = $composer['conflict'] ?? [];

    expect($conflict)->toBeArray();

    foreach ($conflict as $paquete => $restriccion) {
        $minimo = minimoDe($restriccion);

        expect($minimo)->not->toBeNull("La restricción «{$restriccion}» de $paquete no dice cuál es su mínimo.");

        // El nombre del paquete y su piso tienen que estar en la MISMA línea: en
        // cualquier parte de la sección no prueba nada, porque el CHANGELOG puede
        // nombrar el paquete por un motivo que no sea el piso (una corrección, una
        // nota de la versión anterior).
        $menciona = false;

        foreach (explode("\n", $sinPublicar) as $linea) {
            if (str_contains($linea, $paquete) && str_contains($linea, $minimo)) {
                $menciona = true;
                break;
            }
        }

        expect($menciona)
            ->toBeTrue("El CHANGELOG no dice el piso $minimo de $paquete en la línea que lo menciona.");
    }
});

it('anuncia en el CHANGELOG el suelo de Filament que impone el paquete', function () use ($composer) {
    // Este paquete puede no usar Filament: la regla no aplica entonces.
    if (! isset($composer['require']['filament/filament']) && ! isset($composer['require-dev']['filament/filament'])) {
        expect(true)->toBeTrue();

        return;
    }

    $suelo = sueloEfectivoDeFilament($composer);
    $sinPublicar = seccionSinPublicar((string) file_get_contents(__DIR__.'/../CHANGELOG.md'));

    expect($suelo)->not->toBeNull('El paquete no declara filament/filament.');
    expect(str_contains(strtolower($sinPublicar), 'filament'))
        ->toBeTrue('El CHANGELOG no menciona Filament.');

    // El suelo tiene que aparecer en una línea que hable de Filament: en
    // cualquier otra parte de la sección no prueba que el CHANGELOG prometa ese
    // piso para Filament.
    $promete = false;

    foreach (explode("\n", $sinPublicar) as $linea) {
        if (hablaDeFilament($linea) && str_contains($linea, $suelo)) {
            $promete = true;
            break;
        }
    }

    expect($promete)
        ->toBeTrue("El CHANGELOG no menciona el suelo $suelo de Filament en la línea que habla de Filament.");

    // Ninguna línea que hable de Filament puede prometer un suelo distinto del
    // que el paquete impone: ese era el aviso que quedaba vivo en el CHANGELOG
    // ("El piso sigue en `^5.10`") con el suelo ya subido.
    foreach (explode("\n", $sinPublicar) as $linea) {
        if (! hablaDeFilament($linea)) {
            continue;
        }

        // «(antes `^5.10`)» habla del piso que ya no existe: no es una promesa.
        // La forma sin caret («antes `5.10`») también se descarta, porque el
        // estilo de la casa escribe los pisos sin caret.
        $linea = preg_replace('/antes\s*`\^?v?[0-9.]+`/u', '', $linea) ?? $linea;

        foreach (suelosAnunciados($linea) as $anunciado) {
            expect($anunciado)
                ->toBe($suelo, "El CHANGELOG anuncia el suelo ^$anunciado de Filament, pero el paquete impone $suelo.");
        }

        // Una mención sin caret («el piso sigue en `5.10`») también muerde. Sin
        // caret no se puede exigir igualdad: la misma forma sirve para decir
        // «el piso es 5.10» y para decir «probado con 5.12.7», y lo que no
        // puede ser es MENOR que el suelo que el paquete impone.
        foreach (suelosAnunciadosSinCaret($linea) as $anunciado) {
            expect(version_compare($anunciado, $suelo, '>='))
                ->toBeTrue("El CHANGELOG anuncia el suelo $anunciado de Filament, pero el paquete impone $suelo.");
        }
    }
});
