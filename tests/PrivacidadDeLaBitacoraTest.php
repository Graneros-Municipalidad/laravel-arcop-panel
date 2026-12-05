<?php

use Illuminate\Support\Facades\Gate;
use Muni\Arcop\Permisos;
use Muni\Arcop\Tests\Fixtures\UsuarioDePrueba;
use Muni\Arcop\Tests\Fixtures\VecinoDePrueba;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Modelos\EntradaBitacora;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Privacidad\Modelos\Solicitud;
use Muni\Shared\Privacidad\TipoDeSolicitud;

/*
 * CANDADO: LA BITÁCORA NO LLEVA NÚMEROS DE DOCUMENTO.
 *
 * `privacidad_bitacora.datos` es una columna JSON SIN CIFRAR y la tabla es
 * append-only: lo que se escribe ahí no se puede borrar ni corregir después.
 * La anonimización suelta el puntero al titular (`Bitacora::desvincular()`), pero
 * no reescribe la fila. Un RUN que entre una vez en un payload queda para
 * siempre, y en una columna que nadie cifra.
 *
 * Una auditoría del 5-dic-2026 sospechó de tres puntos del panel —las dos
 * llamadas de `RecepcionController` y la de `ExpedienteController`—. Lo que se
 * comprobó es que ninguno escribe un número de documento, y este test es el
 * candado que lo fija para que no vuelva a pasar: si mañana alguien mete el
 * número en un payload, o agrega una clave `run`/`numero_documento` con
 * valor, el test se pone rojo.
 *
 * El criterio es el mismo que aplica el guardián del módulo compartido
 * (`DetectorDeRun`): un payload no puede traer un RUN —de quien sea, no solo
 * del titular—, ni una clave tipo `run`/`rut`/`run_hash`/`numero_documento`/
 * `cedula` con valor. Y es el mismo que el propio paquete compartido declara
 * en su `Bloqueos`: «la invariante de `privacidad_bitacora.datos` es nombres
 * de campo e ids, nunca prosa».
 *
 * ESTE ARCHIVO NO ES UN ARREGLO: el panel no tenía el defecto. Es el candado
 * que lo demuestra.
 */

/**
 * Las claves que el guardián del módulo considera dato de documento.
 *
 * @return array<int, string>
 */
function clavesDeDocumento(): array
{
    return ['run', 'rut', 'run_hash', 'numero_documento', 'numero_cedula', 'cedula', 'documento', 'pasaporte'];
}

/**
 * El patrón de RUN del guardián del módulo compartido (`DetectorDeRun`).
 *
 * No sirve solo el número del titular de prueba: un RUN en un payload es el
 * dato personal de QUIEN SEA que esté ahí —el de un tercero mencionado en un
 * detalle, el de otra persona— y en una bitácora append-only también es
 * imborrable.
 */
function patronDeRun(): string
{
    return '/(?<![\d.])(\d{1,2}\.\d{3}\.\d{3}-[\dkK]|\d{7,8}-[\dkK])(?!\d)/';
}

/**
 * Todas las rutas de un payload donde hay un dato de documento.
 *
 * Dos criterios, los mismos del guardián del módulo: una clave tipo
 * `run`/`rut`/`numero_documento`/`cedula` con valor, y un string con forma de
 * RUN. Recorre también los valores que son arreglos: una clave sospechosa cuyo
 * valor es una lista de nombres de campo (`campos`) no es un dato de
 * documento —allí va el NOMBRE del campo, nunca su valor—, pero una clave
 * sospechosa con un string sí lo es.
 *
 * @param  array<mixed>  $datos
 * @return array<int, string>
 */
function rutasConDatoDeDocumento(array $datos, string $prefijo = ''): array
{
    $encontradas = [];
    $sospechosas = clavesDeDocumento();

    foreach ($datos as $clave => $valor) {
        $ruta = $prefijo === '' ? (string) $clave : $prefijo.'.'.$clave;

        if (in_array(strtolower((string) $clave), $sospechosas, true) && ! empty($valor)) {
            $encontradas[] = $ruta;
        }

        if (is_string($valor) && preg_match(patronDeRun(), $valor) === 1) {
            $encontradas[] = $ruta;
        }

        if (is_array($valor)) {
            $encontradas = array_merge($encontradas, rutasConDatoDeDocumento($valor, $ruta));
        }
    }

    return $encontradas;
}

/**
 * El payload de una entrada de bitácora, serializado como se guarda.
 */
function payloadDe(EntradaBitacora $entrada): string
{
    return (string) json_encode($entrada->datos, JSON_UNESCAPED_UNICODE);
}

beforeEach(function () {
    foreach (Permisos::todos() as $permiso) {
        Gate::define($permiso, fn (): bool => true);
    }

    $this->funcionario = UsuarioDePrueba::create(['name' => 'Ana Soto', 'email' => 'ana@ejemplo.cl']);

    Finalidad::create([
        'sistema' => 'atencionvecino', 'codigo' => 'requerimientos', 'nombre' => 'Requerimientos vecinales',
        'base_licitud' => BaseLicitud::FuncionLegal, 'norma_habilitante' => 'Ley 18.695',
    ]);

    $this->vecino = VecinoDePrueba::create([
        'nombre' => 'Rocío Paredes',
        'documento' => '11.111.111-1',
        'correo' => 'rocio@ejemplo.cl',
        'fecha_nacimiento' => now()->subYears(40)->toDateString(),
    ]);

    $this->actingAs($this->funcionario);
});

it('ningún evento del ciclo del panel lleva el número de documento a la bitácora', function () {
    $numero = (string) $this->vecino->documento;

    // El caso peor del mesón: el funcionario busca a la persona POR SU NÚMERO
    // DE DOCUMENTO, abre su ficha y presenta ese mismo número como credencial.
    buscarTitulares($numero)->assertOk();

    $this->get('/privacidad/solicitudes/recibir/'.referenciaDe($this->vecino))->assertOk();

    // Acceso: se recibe la solicitud y se descarga el expediente, que SÍ lleva
    // el número de documento adentro.
    recibirSolicitud(['credencial' => $numero])->assertRedirect();
    $acceso = Solicitud::where('tipo', TipoDeSolicitud::Acceso->value)->sole();
    $this->get("/privacidad/solicitudes/{$acceso->getKey()}/expediente")->assertOk();

    // Rectificación: se corrige un dato de la persona.
    recibirSolicitud([
        'tipo' => TipoDeSolicitud::Rectificacion->value,
        'detalle' => 'Su correo está mal escrito.',
        'credencial' => $numero,
    ])->assertRedirect();
    $rectificacion = Solicitud::where('tipo', TipoDeSolicitud::Rectificacion->value)->sole();
    $this->post("/privacidad/solicitudes/{$rectificacion->getKey()}/rectificar", [
        'valores' => ['nombre' => 'Rocío Paredes', 'correo' => 'rocio.paredes@ejemplo.cl'],
        'fundamento' => 'Se corrigió el correo que la titular declaró en el mesón.',
    ])->assertRedirect();

    // Supresión: el titular se anonimiza y la bitácora lo prueba.
    recibirSolicitud([
        'tipo' => TipoDeSolicitud::Supresion->value,
        'detalle' => 'Pide que borren sus datos.',
        'credencial' => $numero,
    ])->assertRedirect();
    $supresion = Solicitud::where('tipo', TipoDeSolicitud::Supresion->value)->sole();
    $this->post("/privacidad/solicitudes/{$supresion->getKey()}/suprimir", [
        'fundamento' => 'Ninguna finalidad obliga a conservar: se acoge y se suprime.',
    ])->assertRedirect();

    $entradas = EntradaBitacora::query()->get();

    // Sin rastro no se estaría probando nada: el ciclo tiene que haber escrito.
    expect($entradas->count())->toBeGreaterThan(5);

    foreach ($entradas as $entrada) {
        expect(payloadDe($entrada))
            ->not->toContain($numero, "la entrada «{$entrada->evento}» lleva el número de documento del titular")
            ->and(rutasConDatoDeDocumento((array) $entrada->datos))
            ->toBe([], "la entrada «{$entrada->evento}» tiene una clave de documento con valor");
    }
});

it('los payloads que escribe el panel son solo de identificadores: el contrato, congelado', function () {
    $numero = (string) $this->vecino->documento;

    // Una búsqueda, por el número de documento: el payload lleva el LARGO del
    // término y cuántos resultados dio, nunca el término.
    $this->get('/privacidad/solicitudes/recibir/'.referenciaDe($this->vecino))->assertOk();

    recibirSolicitud(['credencial' => $numero])->assertRedirect();
    $solicitud = Solicitud::sole();
    $this->get("/privacidad/solicitudes/{$solicitud->getKey()}/expediente")->assertOk();

    $busquedas = EntradaBitacora::where('evento', 'arcop.titulares.buscados')->get();

    expect($busquedas->count())->toBeGreaterThan(0);

    foreach ($busquedas as $busqueda) {
        expect($busqueda->datos)->toBe(['termino_largo' => mb_strlen($numero), 'resultados' => 1]);
    }

    // La ficha del titular: sin payload. El titular va en el morph, que la
    // anonimización sabe soltar.
    expect(EntradaBitacora::where('evento', 'arcop.titular.consultado')->sole()->datos)->toBe([]);

    // La descarga del expediente: el id de la solicitud y nada más, aunque el
    // archivo que se descarga sí lleva el número de documento adentro.
    expect(EntradaBitacora::where('evento', 'arcop.expediente.descargado')->sole()->datos)
        ->toBe(['solicitud_id' => $solicitud->getKey()]);
});

it('la credencial que presenta el funcionario no queda escrita en la fila de la solicitud', function () {
    $numero = (string) $this->vecino->documento;

    recibirSolicitud(['credencial' => $numero])->assertRedirect();

    $solicitud = Solicitud::sole();
    $fila = (string) json_encode($solicitud->getAttributes(), JSON_UNESCAPED_UNICODE);

    // El módulo compartido guarda en `verificacion_identidad` lo que el
    // verificador devolvió —el método y su evidencia—, y el verificador es
    // del sistema adoptante. Lo que el PANEL hace es no escribir la credencial
    // que le entregaron: va al verificador y no sale de ahí.
    expect($fila)->not->toContain($numero)
        ->and($solicitud->verificacion_identidad)->not->toHaveKey('credencial')
        ->and($solicitud->verificacion_identidad)->not->toHaveKey('documento');
});

it('el detector del candado ve un RUN aunque no sea el del titular de prueba', function () {
    // Un candado que no ve nada no es un candado: si el detector se rompe,
    // el resto de los tests de este archivo pasarían sin comprobar nada.
    expect(rutasConDatoDeDocumento(['resultados' => 1]))->toBe([])
        // El RUN de un tercero, escrito en un texto.
        ->and(rutasConDatoDeDocumento(['motivo' => 'El RUN es 22.222.222-2']))->not->toBeEmpty()
        // Un RUN sin puntos, como el del maestro de personas.
        ->and(rutasConDatoDeDocumento(['motivo' => 'El RUN es 12345678-9']))->not->toBeEmpty()
        // Una clave de documento con valor, aunque el valor no tenga forma de RUN.
        ->and(rutasConDatoDeDocumento(['numero_documento' => 'X-1234']))->not->toBeEmpty()
        // El nombre del campo 'documento' es un NOMBRE, no un dato: no es defectuoso.
        ->and(rutasConDatoDeDocumento(['campos' => ['nombre', 'documento', 'correo']]))->toBe([]);
});
