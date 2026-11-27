<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentoEmpaque;
use App\Models\EmpleadoHoraOrdinaria;
use App\Models\VinetaRegistro;
use Illuminate\Support\Facades\Schema;
use App\Services\ErpApiService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DocumentoEmpaqueController extends Controller
{
    public function __construct(
        protected ErpApiService $erpService
    ) {}

    /**
     * Get list of packaging documents for a given date and branch.
     * GET /api/documentos-empaques?fecha=YYYY-MM-DD&sucursal=2
     */
    public function index(Request $request): JsonResponse
    {
        $fecha = $request->query('fecha', Carbon::now('America/Tegucigalpa')->toDateString());
        $sucursal = (int) $request->query('sucursal', config('services.erp.default_sucursal', 2));

        $resultado = $this->erpService->obtenerDocumentosEmpaques($fecha, $sucursal);

        return response()->json($resultado);
    }

    /**
     * Aplica las horas y puros al ERP para TODAS las viñetas de un documento.
     *
     * POST /api/documentos-empaques/{documento}/aplicar-horas-erp
     * Body: { fecha?, sucursal?, dry_run? }
     */
    public function aplicarHorasErp(Request $request, string $documento): JsonResponse
    {
        $data = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'sucursal' => ['nullable', 'integer'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $documento = trim($documento);
        if ($documento === '') {
            return response()->json(['message' => 'Documento inválido.'], 422);
        }

        $registros = VinetaRegistro::query()
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->where('documento_numero', $documento)
            ->when(! empty($data['fecha']), fn ($q) => $q->whereDate('fecha_registro', $data['fecha']))
            ->when(! empty($data['sucursal']), fn ($q) => $q->where('sucursal', (int) $data['sucursal']))
            ->orderBy('id')
            ->get();

        // El documento abarca varios dias: si el filtro por fecha no trajo
        // nada (la viñeta se registro en otro dia que el seleccionado), se
        // busca solo por documento para que no salga "no tiene viñetas".
        if ($registros->isEmpty() && ! empty($data['fecha'])) {
            $registros = VinetaRegistro::query()
                ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                ->where('documento_numero', $documento)
                ->when(! empty($data['sucursal']), fn ($q) => $q->where('sucursal', (int) $data['sucursal']))
                ->orderBy('id')
                ->get();
        }

        if ($registros->isEmpty()) {
            return response()->json([
                'message' => 'El documento no tiene viñetas enviadas al ERP para aplicar.',
                'total' => 0,
                'registros' => 0,
                'aplicados' => 0,
                'ya_iguales' => 0,
                'rechazados' => 0,
                'errores' => 0,
                'detalle' => [],
            ], 200);
        }

        // La ORDEN DEL CLIENTE va en la llave: si se agrupa sin ella, dos
        // ordenes del cliente con el mismo producto se suman y el ERP queda
        // con una sola linea (520 en vez de 260 + 260).
        $grupos = $registros->groupBy(fn (VinetaRegistro $r) => implode('|', [
            trim((string) $r->documento_numero),
            (int) $r->actividad_codigo,
            trim((string) $r->orden_del_sistema),
            trim((string) $r->empleado_codigo),
            trim((string) $r->producto_item),
            trim((string) $r->producto_codigo),
            trim((string) ($r->ordenReporte() !== 'N/A' ? $r->ordenReporte() : $r->orden)),
        ]));

        $aplicados = 0;
        $yaIguales = 0;
        $rechazados = 0;
        $errores = 0;
        $detalle = [];

        // Las vinetas POR HORA (al dia) no traen minutos: sin sumar las horas
        // ordinarias del empleado, "Aplicar" mandaba 0 y el ERP quedaba en cero.
        // Se reparten entre las filas del MISMO empleado, con el mismo criterio
        // del ERP: centesimas de hora proporcionales a los puros.
        $repartoOrdinarias = [];

        // Solo los empleados AL DIA (por hora) necesitan las horas ordinarias:
        // sus viñetas no traen minutos. Para los de tarea, las horas ordinarias
        // NO se mandan al ERP (solo las horas de las viñetas).
        $empleadosPorHora = $registros
            ->filter(fn (VinetaRegistro $r) => $r->esPorHoraOrdinario())
            ->map(fn (VinetaRegistro $r) => trim((string) $r->empleado_codigo))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($empleadosPorHora !== [] && Schema::hasTable('empleado_horas_ordinarias')) {
            EmpleadoHoraOrdinaria::query()
                ->where('documento_numero', $documento)
                ->selectRaw('TRIM(empleado_codigo) AS empleado, SUM(minutos) AS minutos')
                ->groupBy('empleado_codigo')
                ->get()
                ->each(function ($ord) use ($grupos, $empleadosPorHora, &$repartoOrdinarias) {
                    $empleado = trim((string) $ord->empleado);
                    $minutosOrd = (int) $ord->minutos;

                    if ($minutosOrd <= 0 || ! in_array($empleado, $empleadosPorHora, true)) {
                        return;
                    }

                    $filas = [];

                    foreach ($grupos as $clave => $items) {
                        if (trim((string) $items->first()->empleado_codigo) !== $empleado) {
                            continue;
                        }

                        $filas[] = ['clave' => $clave, 'puros' => (int) $items->sum('cantidad_puros')];
                    }

                    if ($filas === []) {
                        return;
                    }

                    $totalCentesimas = (int) round(($minutosOrd / 60) * 100);
                    $purosTotal = array_sum(array_column($filas, 'puros'));
                    $asignado = 0;
                    $reparto = [];

                    foreach ($filas as $i => $fila) {
                        $parte = $purosTotal > 0
                            ? (int) floor($totalCentesimas * ($fila['puros'] / $purosTotal))
                            : (int) floor($totalCentesimas / count($filas));

                        $reparto[$i] = $parte;
                        $asignado += $parte;
                    }

                    $resto = $totalCentesimas - $asignado;

                    if ($resto > 0) {
                        $orden = array_keys($filas);
                        usort($orden, fn ($a, $b) => $filas[$b]['puros'] <=> $filas[$a]['puros']);
                        $pos = 0;

                        while ($resto > 0) {
                            $reparto[$orden[$pos % count($orden)]]++;
                            $resto--;
                            $pos++;
                        }
                    }

                    foreach ($filas as $i => $fila) {
                        $repartoOrdinarias[$fila['clave']] = $reparto[$i];
                    }
                });
        }

        foreach ($grupos as $claveGrupo => $items) {
            $primero = $items->first();
            $minutos = (int) $items->sum(fn (VinetaRegistro $r) => (int) ($r->minutos_trabajados ?? 0));
            $puros = (int) $items->sum('cantidad_puros');
            // minutos de vineta + horas ordinarias (1 centesima = 0.6 minuto)
            $minutosTotales = $minutos + ((int) ($repartoOrdinarias[$claveGrupo] ?? 0) * 0.6);
            $horas = round($minutosTotales / 60, 2);

            $precioActividad = (float) $items->max(fn (VinetaRegistro $r) => (float) ($r->precio_mo ?? 0));
            $resultado = $this->erpService->fijarHorasVineta($primero, $horas, $data['sucursal'] ?? null, $puros, $precioActividad > 0 ? $precioActividad : null, null, $data['dry_run'] ?? null);

            $estado = 'error';
            if (! empty($resultado['success'])) {
                if (! empty($resultado['insertado'])) {
                    $estado = 'creado';
                    $aplicados++;
                } elseif (! empty($resultado['cambiado'])) {
                    $estado = 'aplicado';
                    $aplicados++;
                } else {
                    $estado = 'ya_igual';
                    $yaIguales++;
                }
            } elseif (! empty($resultado['error'])) {
                $estado = in_array($resultado['error'], ['documento_aplicado', 'documento_anulado', 'fila_ambigua'], true)
                    ? 'rechazado'
                    : 'error';
                $estado === 'rechazado' ? $rechazados++ : $errores++;
            } else {
                $errores++;
            }

            $detalle[] = [
                'actividad' => $primero->actividad_nombre,
                'orden' => $primero->orden_del_sistema,
                'empleado' => $primero->empleado_codigo,
                'registros' => $items->count(),
                'horas' => $horas,
                'puros' => $puros,
                'estado' => $estado,
                'mensaje' => $resultado['message'] ?? ($resultado['error'] ?? null),
            ];
        }

        // SEGUNDA PASADA: las HORAS por empleado.
        // Los puros ya quedaron separados por orden del cliente (linea), pero
        // al partir el grupo en varias lineas el reparto de horas puede quedar
        // corto. Se deja el total de horas del empleado igual al del sistema,
        // repartido entre SUS lineas (las que ya tienen los puros correctos).
        $horasAjustadas = 0;

        try {
            $porEmpleado = $registros->groupBy(fn (VinetaRegistro $r) => trim((string) $r->empleado_codigo));

            foreach ($porEmpleado as $empleado => $items) {
                if ($empleado === '') {
                    continue;
                }

                $minutos = (int) $items->sum(fn (VinetaRegistro $r) => (int) ($r->minutos_trabajados ?? 0));
                $minutosOrdinarias = 0;

                // Igual que arriba: las horas ordinarias solo cuentan para los
                // empleados AL DIA (sus viñetas no traen minutos).
                if ($items->contains(fn (VinetaRegistro $r) => $r->esPorHoraOrdinario())
                    && Schema::hasTable('empleado_horas_ordinarias')) {
                    $minutosOrdinarias = (int) EmpleadoHoraOrdinaria::query()
                        ->where('documento_numero', $documento)
                        ->whereRaw('TRIM(empleado_codigo) = ?', [$empleado])
                        ->sum('minutos');
                }

                $horasEmpleado = round(($minutos + $minutosOrdinarias) / 60, 2);

                if ($horasEmpleado <= 0) {
                    continue;
                }

                $r = $this->erpService->fijarHorasEmpleadoDocumento(
                    (string) $empleado,
                    $documento,
                    $horasEmpleado,
                    $data['sucursal'] ?? null,
                    $data['dry_run'] ?? null
                );

                if (! empty($r['success'])) {
                    $horasAjustadas++;
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Aplicar: horas por empleado: '.$e->getMessage());
        }

        return response()->json([
            'message' => "Documento $documento: $aplicados actualizados, $yaIguales ya estaban igual, $rechazados rechazados, $errores con error.",
            'horas_empleados' => $horasAjustadas,
            'documento' => $documento,
            'total' => $grupos->count(),
            'registros' => $registros->count(),
            'aplicados' => $aplicados,
            'ya_iguales' => $yaIguales,
            'rechazados' => $rechazados,
            'errores' => $errores,
            'detalle' => $detalle,
        ], 200);
    }

    /**
     * Cambia el modo de pago de un documento completo: por hora (AL DIA) o
     * por tarea (por unidades).
     *
     * - En el sistema: todas las viñetas del documento quedan en ese modo.
     *   Si es por hora, se les quitan los minutos (el precio de mano de obra
     *   se deja como esta, el de la actividad).
     * - En el ERP: se cambia la forma de pago del documento y se dejan las
     *   horas de todas sus filas en 0 (para luego ir sumando las ordinarias).
     *
     * Solo toca ESE documento (sucursal + numero): no mueve otras viñetas,
     * otros documentos ni otros empleados.
     *
     * POST /api/documentos-empaques/{documento}/modo-pago
     * Body: { modo: por_hora|por_tarea, fecha?, sucursal?, dry_run? }
     */
    public function cambiarModoPago(Request $request, string $documento): JsonResponse
    {
        $data = $request->validate([
            'modo' => ['required', 'string', 'in:por_hora,por_tarea'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'sucursal' => ['nullable', 'integer'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $documento = trim($documento);
        if ($documento === '') {
            return response()->json(['message' => 'Documento inválido.'], 422);
        }

        $modo = $data['modo'];
        $porHora = $modo === 'por_hora';
        $dryRun = (bool) ($data['dry_run'] ?? false);
        // Siempre con sucursal: el numero de documento se repite entre sucursales.
        $sucursal = ! empty($data['sucursal'])
            ? (int) $data['sucursal']
            : (int) config('services.erp.default_sucursal', 2);

        $registros = VinetaRegistro::query()
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->where('documento_numero', $documento)
            ->when(! empty($data['fecha']), fn ($q) => $q->whereDate('fecha_registro', $data['fecha']))
            ->where('sucursal', $sucursal)
            ->orderBy('id')
            ->get();

        // El documento abarca varios dias: si el filtro por fecha no trajo
        // nada (la viñeta se registro en otro dia que el seleccionado), se
        // busca solo por documento para que no salga "no tiene viñetas".
        if ($registros->isEmpty() && ! empty($data['fecha'])) {
            $registros = VinetaRegistro::query()
                ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                ->where('documento_numero', $documento)
                ->when(! empty($data['sucursal']), fn ($q) => $q->where('sucursal', (int) $data['sucursal']))
                ->orderBy('id')
                ->get();
        }

        if ($registros->isEmpty()) {
            return response()->json([
                'message' => 'El documento no tiene viñetas activas en el sistema.',
                'documento' => $documento,
                'modo' => $modo,
                'registros' => 0,
                'actualizados' => 0,
            ], 200);
        }

        $actualizados = 0;

        if (! $dryRun) {
            DB::transaction(function () use ($registros, $porHora, &$actualizados) {
                foreach ($registros as $registro) {
                    $payload = is_array($registro->raw_payload) ? $registro->raw_payload : [];
                    $payload['modo_registro'] = $porHora ? 'por_hora' : 'por_tarea';

                    $cambios = ['raw_payload' => $payload];

                    if ($porHora) {
                        $cambios['minutos_trabajados'] = null;
                    }

                    $registro->update($cambios);
                    $actualizados++;
                }
            });

            DocumentoEmpaque::query()
                ->where('numero', $documento)
                ->where('sucursal', $sucursal)
                ->update(['forma_pago' => $porHora ? 1 : 2]);
        }

        $resultadoErp = $this->erpService->cambiarFormaPagoDocumento(
            $documento,
            $sucursal,
            $porHora ? 1 : 2,
            true,
            $dryRun
        );

        $mensajeErp = $resultadoErp['message'] ?? ($resultadoErp['error'] ?? 'Sin respuesta del ERP.');

        return response()->json([
            'message' => $dryRun
                ? 'Simulación: no se cambió nada.'
                : "Documento en modo " . ($porHora ? 'por hora (AL DIA)' : 'por tarea') . ": {$actualizados} viñetas actualizadas. ERP: {$mensajeErp}",
            'documento' => $documento,
            'modo' => $modo,
            'dry_run' => $dryRun,
            'registros' => $registros->count(),
            'actualizados' => $actualizados,
            'erp' => $resultadoErp,
        ], 200);
    }

    /**
     * Register a viñeta directly into ERP.
     * POST /api/registrar-vineta-erp
     */
    public function registrarVinetaErp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fecha' => ['required'],
            'sucursal' => ['required'],
            'documento' => ['required'],
            'forma_pago' => ['required'],
            'bodega_detalle' => ['required'],
            'vineta' => ['required', 'array'],
            'vineta.id_vineta' => ['required'],
            'vineta.item' => ['required'],
            'vineta.codigo_producto' => ['required'],
            'vineta.orden_del_sistema' => ['required'],
            'vineta.orden_del_cliente' => ['required'],
            'vineta.codigo_actividad' => ['required'],
            'vineta.actividad' => ['required'],
            'vineta.empleado_codigo' => ['required'],
            'vineta.empleado_nombre' => ['required'],
            'vineta.cantidad_puros' => ['required'],
            'vineta.minutos_por_vineta' => ['required'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Error de validación al enviar al ERP.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $payload = $request->all();
        $resultado = $this->erpService->registrarVinetaErp($payload);

        // Update local VinetaRegistro if it exists
        $idVineta = $payload['vineta']['id_vineta'] ?? null;
        if ($idVineta) {
            $registro = VinetaRegistro::where('vineta_api_id', $idVineta)
                ->orWhere('codigo_vineta', (string) $idVineta)
                ->orWhere('id', $idVineta)
                ->latest('id')
                ->first();

            if ($registro) {
                $exito = !empty($resultado['success']) || !empty($resultado['ya_registrada']);
                $registro->update([
                    'documento_numero' => $payload['documento'] ?? $registro->documento_numero,
                    'sucursal' => (int) ($payload['sucursal'] ?? $registro->sucursal ?? 2),
                    'erp_enviado' => $exito,
                    'erp_enviado_en' => now(),
                    'erp_respuesta' => $resultado,
                ]);
            }
        }

        $status = (!empty($resultado['success']) || !empty($resultado['ya_registrada'])) ? 200 : 400;
        return response()->json($resultado, $status);
    }
}
