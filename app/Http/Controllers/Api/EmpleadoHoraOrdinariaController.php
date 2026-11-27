<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Empleado;
use App\Models\EmpleadoHoraOrdinaria;
use App\Models\VinetaRegistro;
use App\Support\EmployeeProductionGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmpleadoHoraOrdinariaController extends Controller
{
    private int $metaDiariaMinutos = 750;

    public function __construct()
    {
        $this->metaDiariaMinutos = (int) config('empaque.jornada_max_minutos', 750);
    }

    public function resumenEmpleados(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'fecha' => ['required', 'date_format:Y-m-d'],
                'sucursal' => ['nullable', 'integer'],
            ]);

            $fecha = $data['fecha'];
            $sucursal = isset($data['sucursal']) && (int) $data['sucursal'] > 0 ? (int) $data['sucursal'] : null;
            $tablaDisponible = Schema::hasTable('empleado_horas_ordinarias');
            $hasDocColumnOrdinaria = $tablaDisponible && Schema::hasColumn('empleado_horas_ordinarias', 'documento_numero');
            $hasDocColumnVineta = Schema::hasTable('vineta_registros') && Schema::hasColumn('vineta_registros', 'documento_numero');
            $hasDocEmpaquesTable = Schema::hasTable('documento_empaques');

            // 1. Sync ERP documents safely if service is available
            $docsInfo = collect();
            if ($hasDocEmpaquesTable) {
                try {
                    if (class_exists(\App\Services\ErpApiService::class)) {
                        app(\App\Services\ErpApiService::class)->obtenerDocumentosEmpaques($fecha, $sucursal ?? 2);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('ERP obtenerDocumentosEmpaques in resumenEmpleados: ' . $e->getMessage());
                }

                try {
                    $docsInfo = \App\Models\DocumentoEmpaque::whereDate('fecha', $fecha)
                        ->when($sucursal !== null, fn ($q) => $q->where('sucursal', $sucursal))
                        ->get()
                        ->keyBy(fn ($d) => trim((string)$d->numero));
                } catch (\Throwable $e) {
                    $docsInfo = collect();
                }
            }

            $todosRegistros = collect();
            if (Schema::hasTable('vineta_registros')) {
                $todosRegistros = VinetaRegistro::query()
                    ->whereDate('fecha_registro', $fecha)
                    ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                    ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                    ->orderBy('hora_registro')
                    ->orderBy('id')
                    ->get();
            }

            $registros = $todosRegistros
                ->filter(fn (VinetaRegistro $registro) => ! $registro->esPorHoraOrdinario())
                ->values();

            $registrosPorHora = $todosRegistros
                ->filter(fn (VinetaRegistro $registro) => $registro->esPorHoraOrdinario())
                ->values();

            $codigosOrdinarios = collect();
            if ($tablaDisponible) {
                try {
                    $codigosOrdinarios = EmpleadoHoraOrdinaria::query()
                        ->whereDate('fecha', $fecha)
                        ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                        ->pluck('empleado_codigo')
                        ->map(fn ($c) => trim((string) $c))
                        ->filter()
                        ->unique();
                } catch (\Throwable $e) {
                    $codigosOrdinarios = collect();
                }
            }

            $codigos = $todosRegistros
                ->map(fn (VinetaRegistro $registro) => trim((string) $registro->empleado_codigo))
                ->concat($codigosOrdinarios)
                ->filter()
                ->unique()
                ->values();
            $empleados = Empleado::query()
                ->whereIn('codigo', $codigos)
                ->get()
                ->keyBy(fn (Empleado $empleado) => trim((string) $empleado->codigo));
            $gruposEmpleados = $this->gruposProduccionEmpleados($registros, $empleados);

            $minutosOrdinarios = collect();
            if ($tablaDisponible && $codigos->isNotEmpty()) {
                try {
                    $minutosOrdinarios = EmpleadoHoraOrdinaria::query()
                        ->whereIn('empleado_codigo', $codigos)
                        ->whereDate('fecha', $fecha)
                        ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                        ->selectRaw('empleado_codigo, COALESCE(SUM(minutos), 0) as minutos')
                        ->groupBy('empleado_codigo')
                        ->pluck('minutos', 'empleado_codigo');
                } catch (\Throwable $e) {
                    $minutosOrdinarios = collect();
                }
            }

            $itemsRegulares = collect(['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'])
                ->flatMap(function (string $grupo) use ($registros, $empleados, $gruposEmpleados, $minutosOrdinarios) {
                    return $registros
                        ->filter(
                            fn (VinetaRegistro $registro) => $gruposEmpleados->get(
                                trim((string) $registro->empleado_codigo)
                            ) === $grupo
                        )
                        ->groupBy(fn (VinetaRegistro $registro) => trim((string) $registro->empleado_codigo))
                        ->map(function (Collection $registrosEmpleado, $codigo) use ($grupo, $empleados, $minutosOrdinarios) {
                            /** @var Empleado|null $empleado */
                            $empleado = $empleados->get((string) $codigo);

                            if (! $empleado) {
                                return null;
                            }

                            $minOrdinario = (int) ($minutosOrdinarios->get(trim((string)$empleado->codigo), 0));

                            return [
                                'grupo' => $grupo,
                                'empleado' => $this->empleadoPayload($empleado),
                                'resumen' => $this->resumenRegistrosPayload(
                                    $registrosEmpleado,
                                    $minOrdinario
                                ),
                            ];
                        })
                        ->filter()
                        ->sortBy(fn (array $item) => Str::lower($item['empleado']['nombre']))
                        ->values();
                })
                ->values();

            $itemsHora = $registrosPorHora
                ->groupBy(fn (VinetaRegistro $registro) => trim((string) $registro->empleado_codigo))
                ->map(function (Collection $registrosEmpleado, $codigo) use ($empleados, $minutosOrdinarios) {
                    /** @var Empleado|null $empleado */
                    $empleado = $empleados->get((string) $codigo);

                    if (! $empleado) {
                        return null;
                    }

                    $minOrdinario = (int) ($minutosOrdinarios->get(trim((string)$empleado->codigo), 0));

                    return [
                        'grupo' => 'hora',
                        'empleado' => $this->empleadoPayload($empleado),
                        'resumen' => $this->resumenRegistrosPayload(
                            $registrosEmpleado,
                            $minOrdinario
                        ),
                    ];
                })
                ->filter()
                ->sortBy(fn (array $item) => Str::lower($item['empleado']['nombre']))
                ->values();

            foreach ($codigosOrdinarios as $codigoOrdinario) {
                /** @var Empleado|null $empleado */
                $empleado = $empleados->get((string) $codigoOrdinario);
                if (! $empleado) {
                    continue;
                }

                $alreadyInRegulares = $itemsRegulares->contains(fn ($it) => $it['empleado']['codigo'] === $codigoOrdinario);
                $alreadyInHora = $itemsHora->contains(fn ($it) => $it['empleado']['codigo'] === $codigoOrdinario);

                if (! $alreadyInRegulares && ! $alreadyInHora) {
                    $grupoPuesto = EmployeeProductionGroup::fromCargo($empleado->cargo, $empleado->codigo);
                    $grupoDestino = in_array($grupoPuesto, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)
                        ? $grupoPuesto
                        : 'hora';

                    $minOrdinario = (int) ($minutosOrdinarios->get(trim((string)$empleado->codigo), 0));

                    $itemOrdinario = [
                        'grupo' => $grupoDestino,
                        'empleado' => $this->empleadoPayload($empleado),
                        'resumen' => $this->resumenRegistrosPayload(
                            collect(),
                            $minOrdinario
                        ),
                    ];

                    if ($grupoDestino === 'hora') {
                        $itemsHora->push($itemOrdinario);
                    } else {
                        $itemsRegulares->push($itemOrdinario);
                    }
                }
            }

            // Documents aggregation
            $docNumerosRegistros = collect();
            if ($hasDocColumnVineta) {
                $docNumerosRegistros = $todosRegistros->map(function (VinetaRegistro $registro) {
                    $doc = trim((string) ($registro->documento_numero ?? ''));
                    return $doc !== '' ? $doc : 'sin_documento';
                })->unique();
            }

            $docNumerosOrdinarios = collect();
            if ($hasDocColumnOrdinaria) {
                try {
                    $docNumerosOrdinarios = EmpleadoHoraOrdinaria::query()
                        ->whereDate('fecha', $fecha)
                        ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                        ->pluck('documento_numero')
                        ->map(fn ($doc) => ($doc !== null && trim((string)$doc) !== '') ? trim((string)$doc) : 'sin_documento')
                        ->unique();
                } catch (\Throwable $e) {
                    $docNumerosOrdinarios = collect();
                }
            }

            $docNumerosEmpaques = $docsInfo->keys()->map(fn ($n) => trim((string)$n))->filter()->unique();

            $allDocKeys = $docNumerosEmpaques
                ->concat($docNumerosRegistros)
                ->concat($docNumerosOrdinarios)
                ->unique()
                ->values();

            if ($allDocKeys->isEmpty()) {
                $allDocKeys = collect(['sin_documento']);
            }

            $itemsPorDocumento = collect();
            $documentCounts = [];

            foreach ($allDocKeys as $docKey) {
                $registrosDoc = collect();
                if ($hasDocColumnVineta) {
                    $registrosDoc = $todosRegistros->filter(function (VinetaRegistro $r) use ($docKey) {
                        $doc = trim((string) ($r->documento_numero ?? ''));
                        if ($docKey === 'sin_documento') {
                            return $doc === '';
                        }
                        return $doc === (string) $docKey;
                    });
                } elseif ($docKey === 'sin_documento') {
                    $registrosDoc = $todosRegistros;
                }

                $codigosDoc = $registrosDoc->map(fn (VinetaRegistro $r) => trim((string) $r->empleado_codigo))->unique();

                $minutosOrdinariosDoc = collect();
                if ($hasDocColumnOrdinaria) {
                    try {
                        $minutosOrdinariosDoc = EmpleadoHoraOrdinaria::query()
                            ->whereDate('fecha', $fecha)
                            ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                            ->when($docKey === 'sin_documento', function ($q) {
                                $q->where(fn ($sub) => $sub->whereNull('documento_numero')->orWhere('documento_numero', ''));
                            }, function ($q) use ($docKey) {
                                $q->where('documento_numero', $docKey);
                            })
                            ->selectRaw('empleado_codigo, COALESCE(SUM(minutos), 0) as minutos')
                            ->groupBy('empleado_codigo')
                            ->pluck('minutos', 'empleado_codigo');

                        $codigosDoc = $codigosDoc->concat($minutosOrdinariosDoc->keys()->map(fn ($k) => trim((string)$k)))->unique();
                    } catch (\Throwable $e) {
                        $minutosOrdinariosDoc = collect();
                    }
                }

                $empleadosEnDoc = $codigosDoc->map(function ($codigo) use ($docKey, $empleados, $registrosDoc, $minutosOrdinariosDoc) {
                    $empleado = $empleados->get((string) $codigo);
                    if (! $empleado) {
                        return null;
                    }

                    $regsEmp = $registrosDoc->where('empleado_codigo', $codigo);
                    $minOrdDoc = (int) ($minutosOrdinariosDoc->get(trim((string)$empleado->codigo), 0));

                    return [
                        'grupo' => (string) $docKey,
                        'documento_numero' => $docKey === 'sin_documento' ? null : (string) $docKey,
                        'empleado' => $this->empleadoPayload($empleado),
                        'resumen' => $this->resumenRegistrosPayload(
                            $regsEmp,
                            $minOrdDoc
                        ),
                    ];
                })->filter()->sortBy(fn (array $item) => Str::lower($item['empleado']['nombre']))->values();

                $documentCounts[(string) $docKey] = $empleadosEnDoc->count();
                $itemsPorDocumento = $itemsPorDocumento->concat($empleadosEnDoc);
            }

            $grupoFiltro = $request->get('grupo');
            if ($grupoFiltro && $itemsPorDocumento->contains('grupo', $grupoFiltro)) {
                $items = $itemsPorDocumento->where('grupo', $grupoFiltro)->values();
            } else {
                $items = $itemsPorDocumento->values();
            }

            $documentosLista = $allDocKeys->map(function ($k) use ($documentCounts, $docsInfo) {
                $docModel = $docsInfo->get((string) $k);
                $obs = $docModel?->observaciones ? trim($docModel->observaciones) : null;
                $desc = $docModel?->descripcion ? trim($docModel->descripcion) : null;
                $displayText = $obs ?: $desc;

                return [
                    'key' => (string) $k,
                    'label' => $k === 'sin_documento'
                        ? 'Sin documento'
                        : ($displayText ? 'Doc. #' . $k . ' · ' . $displayText : 'Doc. #' . $k),
                    'numero' => $k === 'sin_documento' ? null : (string) $k,
                    'descripcion' => $docModel?->descripcion,
                    'observaciones' => $docModel?->observaciones,
                    'total' => $docModel ? (int) $docModel->total : null,
                    'count' => $documentCounts[(string) $k] ?? 0,
                ];
            })->values();

            $legacyGrupos = [
                'rezago' => $itemsRegulares->where('grupo', 'rezago')->count(),
                'anillado' => $itemsRegulares->where('grupo', 'anillado')->count(),
                'llenado' => $itemsRegulares->where('grupo', 'llenado')->count(),
                'limpieza' => $itemsRegulares->where('grupo', 'limpieza')->count(),
                'prensado' => $itemsRegulares->where('grupo', 'prensado')->count(),
                'rolado' => $itemsRegulares->where('grupo', 'rolado')->count(),
                'hora' => $itemsHora->count(),
            ];

            return response()->json([
                'message' => 'Resumen de horas ordinarias encontrado.',
                'fecha' => $fecha,
                'tabla_disponible' => $tablaDisponible,
                'grupos' => array_merge($legacyGrupos, $documentCounts),
                'documentos' => $documentosLista,
                'empleados' => $items,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error en resumenEmpleados: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return response()->json([
                'message' => 'Error al cargar el resumen de horas ordinarias: ' . $e->getMessage(),
                'error' => $e->getMessage(),
                'fecha' => $request->query('fecha', date('Y-m-d')),
                'tabla_disponible' => false,
                'grupos' => [],
                'documentos' => [
                    [
                        'key' => 'sin_documento',
                        'label' => 'Sin documento',
                        'count' => 0,
                    ],
                ],
                'empleados' => [],
            ], 200);
        }
    }

    public function index(Request $request, Empleado $empleado): JsonResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'grupo' => ['nullable', 'string', 'max:50'],
            'sucursal' => ['nullable', 'integer'],
        ]);

        $fecha = $data['fecha'];
        $grupo = $data['grupo'] ?? null;
        $sucursal = isset($data['sucursal']) && (int) $data['sucursal'] > 0 ? (int) $data['sucursal'] : null;
        $tablaDisponible = Schema::hasTable('empleado_horas_ordinarias');
        $ordinarias = collect();

        if ($tablaDisponible) {
            $ordinarias = EmpleadoHoraOrdinaria::query()
                ->where('empleado_codigo', $empleado->codigo)
                ->whereDate('fecha', $fecha)
                ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        $cajones = collect();

        if (Schema::hasTable('vineta_registros')) {
            if ($grupo === 'hora') {
                $cajones = VinetaRegistro::query()
                    ->where('empleado_codigo', $empleado->codigo)
                    ->whereDate('fecha_registro', $fecha)
                    ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                    ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                    ->orderBy('hora_registro')
                    ->orderBy('id')
                    ->get()
                    ->filter(fn (VinetaRegistro $registro) => $registro->esPorHoraOrdinario())
                    ->values();
            } else if ($grupo === 'sin_documento') {
                $cajones = VinetaRegistro::query()
                    ->where('empleado_codigo', $empleado->codigo)
                    ->whereDate('fecha_registro', $fecha)
                    ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                    ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                    ->where(fn ($q) => $q->whereNull('documento_numero')->orWhere('documento_numero', ''))
                    ->orderBy('hora_registro')
                    ->orderBy('id')
                    ->get();
            } else if ($grupo !== null && $grupo !== 'todos' && ! in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
                if (Schema::hasColumn('vineta_registros', 'documento_numero')) {
                    $cajones = VinetaRegistro::query()
                        ->where('empleado_codigo', $empleado->codigo)
                        ->whereDate('fecha_registro', $fecha)
                        ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                        ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
                        ->where('documento_numero', (string) $grupo)
                        ->orderBy('hora_registro')
                        ->orderBy('id')
                        ->get();
                } else {
                    $cajones = collect();
                }
            } else if (Schema::hasColumn('vineta_registros', 'minutos_trabajados')) {
                $cajones = $this->registrosTareaEmpleado($empleado, $fecha, $sucursal);

                // Grupo de ACTIVIDAD: se filtra por la actividad de cada vineta
                // (no por el cargo del empleado, que puede tener varios grupos el mismo dia).
                if ($grupo !== null && $grupo !== 'todos' && in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
                    $cajones = $cajones
                        ->filter(fn (VinetaRegistro $registro) => $this->grupoActividadRegistro($registro) === $grupo)
                        ->values();
                }
            }
        }

        // Las horas ordinarias SIEMPRE se muestran: se toman por empleado + fecha,
        // sin filtrar por documento (asi aparecen aunque tengan documento o no).
        $minutosOrdinarios = (int) $ordinarias->sum('minutos');

        return response()->json([
            'message' => 'Horas ordinarias encontradas.',
            'tabla_disponible' => $tablaDisponible,
            'empleado' => $this->empleadoPayload($empleado),
            'fecha' => $fecha,
            'grupo' => $grupo,
            'resumen' => $this->resumenPayload(
                $grupo === 'hora' ? 0 : (int) $cajones->sum('minutos_trabajados'),
                $minutosOrdinarios,
                $cajones->count(),
                (int) $cajones->sum('cantidad_puros'),
                (int) $cajones->sum(fn (VinetaRegistro $registro) => $registro->total_actividades)
            ),
            'summary' => $this->resumenPayload(
                $grupo === 'hora' ? 0 : (int) $cajones->sum('minutos_trabajados'),
                $minutosOrdinarios,
                $cajones->count(),
                (int) $cajones->sum('cantidad_puros'),
                (int) $cajones->sum(fn (VinetaRegistro $registro) => $registro->total_actividades)
            ),
            'jornada_laboral' => $grupo === 'hora' ? null : $this->jornadaLaboralPayload($cajones),
            'cajones' => $cajones->map(fn (VinetaRegistro $registro) => $this->cajonPayload($registro))->values(),
            'horas_ordinarias' => $ordinarias->map(fn (EmpleadoHoraOrdinaria $hora) => $this->horaPayload($hora))->values(),
        ]);
    }

    public function store(Request $request, Empleado $empleado): JsonResponse
    {
        if (! Schema::hasTable('empleado_horas_ordinarias')) {
            return response()->json([
                'message' => 'La tabla de horas ordinarias no existe. Ejecuta la migracion pendiente.',
            ], 409);
        }

        $data = $this->validatedHoraData($request);
        $sucursal = $request->input('sucursal') ? (int) $request->input('sucursal') : null;
        $documentoNumero = $request->input('documento_numero');
        $documentoEmpaqueId = $request->input('documento_empaque_id');

        // Si no viene el documento, inferirlo de las viñetas del empleado para esa
        // fecha. Solo cuando hay un unico documento (si hay varios, se deja NULL).
        if ((! $documentoNumero || trim((string) $documentoNumero) === '')
            && Schema::hasTable('vineta_registros')
            && Schema::hasColumn('vineta_registros', 'documento_numero')) {
            $docs = VinetaRegistro::query()
                ->where('empleado_codigo', $empleado->codigo)
                ->whereDate('fecha_registro', $data['fecha'])
                ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
                ->whereNotNull('documento_numero')
                ->where('documento_numero', '<>', '')
                ->distinct()
                ->pluck('documento_numero');

            if ($docs->count() === 1) {
                $documentoNumero = $docs->first();
            }
        }

        if ((! $documentoEmpaqueId || (int) $documentoEmpaqueId <= 0)
            && $documentoNumero
            && Schema::hasTable('documento_empaques')) {
            $documentoEmpaqueId = \App\Models\DocumentoEmpaque::query()
                ->where('numero', $documentoNumero)
                ->value('id');
        }

        $payload = [
            'empleado_id' => $empleado->id,
            'registrado_por_user_id' => $request->user()?->id,
            'empleado_codigo' => $empleado->codigo,
            'empleado_nombre' => $empleado->nombre,
            'fecha' => $data['fecha'],
            'minutos' => $data['minutos_total'],
            'observacion' => $data['observacion'],
            'sucursal' => $sucursal,
            'registrado_por_nombre' => $request->user()?->name,
        ];
        if (Schema::hasColumn('empleado_horas_ordinarias', 'documento_numero')) {
            $payload['documento_numero'] = $documentoNumero;
        }
        if (Schema::hasColumn('empleado_horas_ordinarias', 'documento_empaque_id')) {
            $payload['documento_empaque_id'] = $documentoEmpaqueId ?: null;
        }

        $hora = EmpleadoHoraOrdinaria::create($payload);

        $erp = $request->boolean('sincronizar_erp', true)
            ? $this->sincronizarHorasOrdinarias(
                $empleado,
                $data['fecha'],
                $documentoNumero ? (string) $documentoNumero : null,
                $sucursal
            )
            : null;

        return response()->json([
            'message' => 'Hora ordinaria agregada correctamente.',
            'hora_ordinaria' => $this->horaPayload($hora),
            'erp' => $erp,
        ], 201);
    }

    public function update(Request $request, Empleado $empleado, EmpleadoHoraOrdinaria $horaOrdinaria): JsonResponse
    {
        if ($horaOrdinaria->empleado_codigo !== $empleado->codigo) {
            abort(404);
        }

        $data = $this->validatedHoraData($request);

        $horaOrdinaria->update([
            'fecha' => $data['fecha'],
            'minutos' => $data['minutos_total'],
            'observacion' => $data['observacion'],
        ]);

        $documento = Schema::hasColumn('empleado_horas_ordinarias', 'documento_numero')
            ? $horaOrdinaria->documento_numero
            : null;

        $erp = $request->boolean('sincronizar_erp', true)
            ? $this->sincronizarHorasOrdinarias(
                $empleado,
                $data['fecha'],
                $documento ? (string) $documento : null,
                $horaOrdinaria->sucursal ? (int) $horaOrdinaria->sucursal : null
            )
            : null;

        return response()->json([
            'message' => 'Hora ordinaria actualizada correctamente.',
            'hora_ordinaria' => $this->horaPayload($horaOrdinaria->refresh()),
            'erp' => $erp,
        ]);
    }

    public function destroy(Empleado $empleado, EmpleadoHoraOrdinaria $horaOrdinaria): JsonResponse
    {
        if ($horaOrdinaria->empleado_codigo !== $empleado->codigo) {
            abort(404);
        }

        $horaOrdinaria->delete();

        return response()->json([
            'message' => 'Hora ordinaria eliminada correctamente.',
        ]);
    }

    public function distributeJornada(Request $request, Empleado $empleado): JsonResponse
    {
        if (! Schema::hasTable('vineta_registros') || ! Schema::hasColumn('vineta_registros', 'minutos_trabajados')) {
            return response()->json([
                'message' => 'La tabla de registros no permite distribuir minutos trabajados.',
            ], 409);
        }

        $data = $this->validatedJornadaData($request);
        $fecha = $data['fecha'];
        $grupo = $data['grupo'] ?? null;
        $totalMinutes = $data['minutos_total'];
        $sucursal = $request->input('sucursal') ? (int) $request->input('sucursal') : null;
        $registros = $this->registrosTareaEmpleado($empleado, $fecha, $sucursal);
        if ($grupo === 'sin_documento') {
            $registros = $registros->filter(fn ($r) => empty($r->documento_numero));
        } elseif ($grupo !== null && $grupo !== 'todos' && ! in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
            $registros = $registros->filter(fn ($r) => (string) $r->documento_numero === (string) $grupo);
        } elseif ($grupo !== null && $grupo !== 'todos') {
            // Grupo de ACTIVIDAD (rezago/anillado/llenado/...): se filtra por la
            // actividad de cada vineta, no por el cargo del empleado. Un empleado
            // puede tener vinetas de varios grupos el mismo dia.
            $registros = $registros
                ->filter(fn (VinetaRegistro $r) => $this->grupoActividadRegistro($r) === $grupo)
                ->values();
        }

        if ($registros->isEmpty()) {
            throw ValidationException::withMessages([
                'fecha' => $grupo === null
                    ? 'Este empleado no tiene viñetas activas para distribuir jornada en la fecha seleccionada.'
                    : 'Este empleado no tiene viñetas activas del grupo seleccionado para distribuir jornada en la fecha seleccionada.',
            ]);
        }

        $reparto = $this->repartirMinutosPorPuros($registros->values(), $totalMinutes);

        DB::transaction(function () use ($registros, $reparto) {
            foreach ($registros->values() as $index => $registro) {
                $registro->update([
                    'minutos_trabajados' => $reparto[$index] ?? 0,
                ]);
            }
        });

        return response()->json([
            'message' => 'Jornada laboral distribuida correctamente.',
            'registros_actualizados' => $registros->count(),
            'minutos_distribuidos' => $totalMinutes,
            'tiempo_distribuido_texto' => VinetaRegistro::minutosATiempoTexto($totalMinutes),
        ]);
    }

    public function destroyJornada(Request $request, Empleado $empleado): JsonResponse
    {
        if (! Schema::hasTable('vineta_registros') || ! Schema::hasColumn('vineta_registros', 'minutos_trabajados')) {
            return response()->json([
                'message' => 'La tabla de registros no permite eliminar la jornada laboral.',
            ], 409);
        }

        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'grupo' => ['nullable', 'string', 'in:rezago,anillado,llenado,limpieza,prensado,rolado'],
        ]);
        $registros = $this->registrosTareaEmpleado($empleado, $data['fecha']);
        $grupo = $data['grupo'] ?? null;
        $grupoEmpleado = $this->grupoProduccionEmpleado($empleado, $registros);

        if ($grupo !== null && $grupoEmpleado !== $grupo) {
            $registros = collect();
        }

        if ($registros->isEmpty()) {
            throw ValidationException::withMessages([
                'fecha' => 'Este empleado no tiene una jornada distribuida en la fecha seleccionada.',
            ]);
        }

        DB::transaction(function () use ($registros) {
            foreach ($registros as $registro) {
                $registro->update(['minutos_trabajados' => null]);
            }
        });

        return response()->json([
            'message' => 'Distribucion de jornada laboral eliminada correctamente.',
            'registros_actualizados' => $registros->count(),
        ]);
    }

    public function distributeGlobal(Request $request): JsonResponse
    {
        if (! Schema::hasTable('vineta_registros') || ! Schema::hasColumn('vineta_registros', 'minutos_trabajados')) {
            return response()->json([
                'message' => 'La tabla de registros no permite distribuir minutos trabajados.',
            ], 409);
        }

        $data = $this->validatedJornadaData($request);
        $fecha = $data['fecha'];
        $grupo = $data['grupo'] ?? null;
        $totalMinutes = $data['minutos_total'];
        $sucursal = $request->input('sucursal') ? (int) $request->input('sucursal') : null;

        $registros = VinetaRegistro::query()
            ->whereDate('fecha_registro', $fecha)
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
            ->orderBy('fecha_registro')
            ->orderBy('hora_registro')
            ->orderBy('id')
            ->get()
            ->filter(fn (VinetaRegistro $registro) => ! $registro->esPorHoraOrdinario())
            ->values();

        $codigos = $registros->pluck('empleado_codigo')->filter()->unique()->values();
        $empleados = Empleado::query()->whereIn('codigo', $codigos)->get()->keyBy('codigo');
        $gruposEmpleados = $this->gruposProduccionEmpleados($registros, $empleados);

        $empleadosActualizados = 0;
        $registrosActualizados = 0;

        DB::transaction(function () use ($registros, $gruposEmpleados, $grupo, $totalMinutes, &$empleadosActualizados, &$registrosActualizados) {
            $porEmpleado = $registros->groupBy('empleado_codigo');

            foreach ($porEmpleado as $codigo => $registrosEmpleado) {
                if ($grupo !== null && $grupo !== 'todos') {
                    if ($grupo === 'sin_documento') {
                        $registrosEmpleado = $registrosEmpleado->filter(fn ($r) => empty($r->documento_numero));
                    } elseif (! in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
                        $registrosEmpleado = $registrosEmpleado->filter(fn ($r) => (string) $r->documento_numero === (string) $grupo);
                    } else {
                        // Grupo de ACTIVIDAD: se filtra por la actividad de cada vineta
                        $registrosEmpleado = $registrosEmpleado
                            ->filter(fn (VinetaRegistro $r) => $this->grupoActividadRegistro($r) === $grupo)
                            ->values();
                    }
                }

                if ($registrosEmpleado->isEmpty()) {
                    continue;
                }

                $reparto = $this->repartirMinutosPorPuros($registrosEmpleado->values(), $totalMinutes);

                foreach ($registrosEmpleado->values() as $index => $registro) {
                    $registro->update([
                        'minutos_trabajados' => $reparto[$index] ?? 0,
                    ]);
                    $registrosActualizados++;
                }

                $empleadosActualizados++;
            }
        });

        if ($empleadosActualizados === 0) {
            throw ValidationException::withMessages([
                'fecha' => 'No se encontraron registros activos para distribuir jornada en la fecha y grupo seleccionados.',
            ]);
        }

        return response()->json([
            'message' => "Jornada distribuida correctamente a {$empleadosActualizados} empleado(s).",
            'empleados_actualizados' => $empleadosActualizados,
            'registros_actualizados' => $registrosActualizados,
            'minutos_distribuidos' => $totalMinutes,
            'tiempo_distribuido_texto' => VinetaRegistro::minutosATiempoTexto($totalMinutes),
        ]);
    }

    public function destroyGlobal(Request $request): JsonResponse
    {
        if (! Schema::hasTable('vineta_registros') || ! Schema::hasColumn('vineta_registros', 'minutos_trabajados')) {
            return response()->json([
                'message' => 'La tabla de registros no permite eliminar la jornada laboral.',
            ], 409);
        }

        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'grupo' => ['nullable', 'string', 'in:rezago,anillado,llenado,limpieza,prensado,rolado'],
        ]);
        $fecha = $data['fecha'];
        $grupo = $data['grupo'] ?? null;

        $registros = VinetaRegistro::query()
            ->whereDate('fecha_registro', $fecha)
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->whereNotNull('minutos_trabajados')
            ->get();

        $codigos = $registros->pluck('empleado_codigo')->filter()->unique()->values();
        $empleados = Empleado::query()->whereIn('codigo', $codigos)->get()->keyBy('codigo');
        $gruposEmpleados = $this->gruposProduccionEmpleados($registros, $empleados);

        $eliminados = 0;

        DB::transaction(function () use ($registros, $gruposEmpleados, $grupo, &$eliminados) {
            foreach ($registros as $registro) {
                if ($grupo !== null && $gruposEmpleados->get((string) $registro->empleado_codigo) !== $grupo) {
                    continue;
                }

                $registro->update(['minutos_trabajados' => null]);
                $eliminados++;
            }
        });

        return response()->json([
            'message' => "Distribución de jornada eliminada correctamente ({$eliminados} registros actualizados).",
            'registros_actualizados' => $eliminados,
        ]);
    }

    /**
     * Boton "Aplicar ajuste de horas": deja el ERP con las horas que tiene el
     * sistema para ese empleado en la fecha (y grupo/documento si se indica).
     *
     * Solo toca HorasTrabajadas. Solo registros ya enviados al ERP, con
     * documento, y con el documento todavia abierto.
     *
     * POST /api/empleados/{empleado}/horas-ordinarias/aplicar-erp
     */
    public function aplicarHorasErp(Request $request, Empleado $empleado): JsonResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'grupo' => ['nullable', 'string', 'max:50'],
            'marca' => ['nullable', 'string', 'max:120'],
            'sucursal' => ['nullable', 'integer'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $fecha = $data['fecha'];
        $grupo = $data['grupo'] ?? null;
        $marcaFiltro = trim((string) ($data['marca'] ?? ''));
        $sucursal = ! empty($data['sucursal']) ? (int) $data['sucursal'] : null;
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $registros = $this->registrosTareaEmpleado($empleado, $fecha, $sucursal, true);

        if ($marcaFiltro !== '') {
            $registros = $registros
                ->filter(fn (VinetaRegistro $r) => strcasecmp(trim((string) $r->marca), $marcaFiltro) === 0)
                ->values();
        }

        if ($grupo === 'sin_documento') {
            $registros = $registros->filter(fn ($r) => empty($r->documento_numero));
        } elseif ($grupo !== null && $grupo !== 'todos' && ! in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
            $registros = $registros->filter(fn ($r) => (string) $r->documento_numero === (string) $grupo);
        } elseif ($grupo !== null && $grupo !== 'todos') {
            $registros = $registros
                ->filter(fn (VinetaRegistro $r) => $this->grupoActividadRegistro($r) === $grupo)
                ->values();
        }

        $conDocumento = $registros->filter(fn (VinetaRegistro $r) => trim((string) $r->documento_numero) !== '');
        $enviados = $conDocumento;

        if ($enviados->isEmpty()) {
            return response()->json([
                'message' => $conDocumento->isEmpty()
                    ? 'No hay registros con documento para aplicar al ERP.'
                    : 'No hay registros para aplicar al ERP.',
                'total' => 0,
                'aplicados' => 0,
                'ya_iguales' => 0,
                'rechazados' => 0,
                'errores' => 0,
                'detalle' => [],
            ], 200);
        }

        $servicio = app(\App\Services\ErpApiService::class);
        $aplicados = 0;
        $yaIguales = 0;
        $rechazados = 0;
        $errores = 0;
        $detalle = [];

        // Se agrupa por la llave del ERP: documento + actividad + orden + empleado.
        // El ERP acumula las viñetas de esa llave, asi que se manda el TOTAL
        // del sistema (puros y horas), no el valor de una viñeta sola.
        $grupos = $enviados->groupBy(fn (VinetaRegistro $r) => implode('|', [
            trim((string) $r->documento_numero),
            (int) $r->actividad_codigo,
            trim((string) $r->orden_del_sistema),
            trim((string) $r->empleado_codigo),
            trim((string) $r->producto_item),
            trim((string) $r->producto_codigo),
        ]));

        // Las viñetas POR HORA (al dia) no traen minutos: sin sumar las horas
        // ordinarias del empleado, el "Aplicar" mandaba 0 y el ERP quedaba en
        // cero. Se reparten entre las filas del mismo documento, igual que lo
        // hace el ERP (centesimas proporcionales a los puros).
        $horasOrdinarias = [];

        // Solo si el empleado es AL DIA (por hora): sus viñetas no traen
        // minutos. Para los de tarea, las horas ordinarias NO se mandan al ERP.
        if ($enviados->contains(fn (VinetaRegistro $r) => $r->esPorHoraOrdinario())
            && Schema::hasTable('empleado_horas_ordinarias')) {
            EmpleadoHoraOrdinaria::query()
                ->where('empleado_codigo', $empleado->codigo)
                ->whereDate('fecha', $fecha)
                ->when($sucursal !== null, fn ($q) => $q->where('sucursal', $sucursal))
                ->get()
                ->each(function ($hora) use (&$horasOrdinarias) {
                    $documento = trim((string) ($hora->documento_numero ?? ''));

                    if ($documento === '' || $documento === 'sin_documento') {
                        return;
                    }

                    $horasOrdinarias[$documento] = ($horasOrdinarias[$documento] ?? 0) + (int) $hora->minutos;
                });
        }

        $repartoOrdinarias = [];

        if ($horasOrdinarias !== []) {
            $porDocumento = [];

            foreach ($grupos as $clave => $items) {
                $documento = trim((string) $items->first()->documento_numero);

                if (! isset($horasOrdinarias[$documento])) {
                    continue;
                }

                $porDocumento[$documento][] = [
                    'clave' => $clave,
                    'puros' => (int) $items->sum('cantidad_puros'),
                ];
            }

            foreach ($horasOrdinarias as $documento => $minutosOrdinarios) {
                if (! isset($porDocumento[$documento]) || $minutosOrdinarios <= 0) {
                    continue;
                }

                $filas = $porDocumento[$documento];
                $totalCentesimas = (int) round(($minutosOrdinarios / 60) * 100);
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
            }
        }

        foreach ($grupos as $claveGrupo => $items) {
            $primero = $items->first();
            $minutos = (int) $items->sum(fn (VinetaRegistro $r) => (int) ($r->minutos_trabajados ?? 0));
            $puros = (int) $items->sum('cantidad_puros');

            // Minutos de viñeta + horas ordinarias (1 centesima = 0.6 minuto).
            $minutosTotales = $minutos + ((int) ($repartoOrdinarias[$claveGrupo] ?? 0) * 0.6);
            $horas = round($minutosTotales / 60, 2);

            $precioActividad = (float) $items->max(fn (VinetaRegistro $r) => (float) ($r->precio_mo ?? 0));
            $resultado = $servicio->fijarHorasVineta($primero, $horas, $sucursal, $puros, $precioActividad > 0 ? $precioActividad : null, null, $dryRun);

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
                'documento' => $primero->documento_numero,
                'actividad' => $primero->actividad_nombre,
                'orden' => $primero->orden_del_sistema,
                'empleado' => $primero->empleado_codigo,
                'registros' => $items->count(),
                'minutos' => $minutos,
                'horas' => $horas,
                'puros' => $puros,
                'estado' => $estado,
                'mensaje' => $resultado['message'] ?? ($resultado['error'] ?? null),
            ];
        }

        $mensaje = $dryRun
            ? 'Simulación: no se modificó el ERP.'
            : "Ajuste aplicado: {$aplicados} actualizados, {$yaIguales} ya estaban igual, {$rechazados} rechazados, {$errores} con error.";

        return response()->json([
            'message' => $mensaje,
            'dry_run' => $dryRun,
            'total' => $grupos->count(),
            'registros' => $enviados->count(),
            'aplicados' => $aplicados,
            'ya_iguales' => $yaIguales,
            'rechazados' => $rechazados,
            'errores' => $errores,
            'detalle' => $detalle,
        ], 200);
    }

    /**
     * Igual que aplicarHorasErp pero buscando al empleado por codigo.
     * Lo usa la app desde "Viñetas del empleado" (aplicar por marca).
     *
     * POST /api/empleados/aplicar-erp
     */
    public function aplicarHorasErpPorCodigo(Request $request): JsonResponse
    {
        $codigo = trim((string) $request->input('empleado_codigo', ''));

        if ($codigo === '') {
            return response()->json(['message' => 'Falta el código del empleado.'], 422);
        }

        $empleado = Empleado::query()->where('codigo', $codigo)->first();

        if (! $empleado) {
            return response()->json(['message' => 'No se encontró el empleado '.$codigo.'.'], 404);
        }

        return $this->aplicarHorasErp($request, $empleado);
    }

    public function storeGlobal(Request $request): JsonResponse
    {
        if (! Schema::hasTable('empleado_horas_ordinarias')) {
            return response()->json([
                'message' => 'La tabla de horas ordinarias no existe. Ejecuta la migracion pendiente.',
            ], 409);
        }

        $request->validate([
            'grupo' => ['nullable', 'string', 'max:50'],
        ]);

        $data = $this->validatedHoraData($request);
        $fecha = $data['fecha'];
        $grupo = $request->input('grupo');
        $sucursal = $request->input('sucursal') ? (int) $request->input('sucursal') : null;

        $registros = VinetaRegistro::query()
            ->whereDate('fecha_registro', $fecha)
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
            ->get();

        if ($grupo === 'hora') {
            $registros = $registros->filter(fn (VinetaRegistro $registro) => $registro->esPorHoraOrdinario());
        } elseif ($grupo === 'sin_documento') {
            $registros = $registros->filter(fn (VinetaRegistro $registro) => empty($registro->documento_numero));
        } elseif ($grupo !== null && $grupo !== 'todos' && ! in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
            $registros = $registros->filter(fn (VinetaRegistro $registro) => (string) $registro->documento_numero === (string) $grupo);
        }

        $codigos = $registros->pluck('empleado_codigo')->filter()->unique()->values();
        $empleados = Empleado::query()->whereIn('codigo', $codigos)->get()->keyBy(fn ($e) => trim((string) $e->codigo));

        if ($grupo !== null && in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
            $gruposEmpleados = $this->gruposProduccionEmpleados($registros, $empleados);
            $empleados = $empleados->filter(fn (Empleado $empleado) => $gruposEmpleados->get(trim((string) $empleado->codigo)) === $grupo);
        }

        if ($empleados->isEmpty()) {
            throw ValidationException::withMessages([
                'fecha' => 'No se encontraron empleados en el grupo y fecha seleccionados para agregar horas ordinarias.',
            ]);
        }

        $userId = $request->user()?->id;
        $userName = $request->user()?->name;
        $docNumeroParaGuardar = ($grupo !== null && ! in_array($grupo, ['sin_documento', 'rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado', 'hora', 'todos'], true)) ? (string) $grupo : null;
        $creados = 0;

        $hasDocCol = Schema::hasColumn('empleado_horas_ordinarias', 'documento_numero');

        DB::transaction(function () use ($empleados, $data, $userId, $userName, $docNumeroParaGuardar, $sucursal, $hasDocCol, &$creados) {
            foreach ($empleados as $empleado) {
                $createPayload = [
                    'empleado_id' => $empleado->id,
                    'registrado_por_user_id' => $userId,
                    'empleado_codigo' => $empleado->codigo,
                    'empleado_nombre' => $empleado->nombre,
                    'fecha' => $data['fecha'],
                    'minutos' => $data['minutos_total'],
                    'observacion' => $data['observacion'],
                    'sucursal' => $sucursal,
                    'registrado_por_nombre' => $userName,
                ];
                if ($hasDocCol) {
                    $createPayload['documento_numero'] = $docNumeroParaGuardar;
                }
                EmpleadoHoraOrdinaria::create($createPayload);
                $creados++;
            }
        });

        $erp = [];

        if ($request->boolean('sincronizar_erp', true)) {
            foreach ($empleados as $empleado) {
                $resultado = $this->sincronizarHorasOrdinarias(
                    $empleado,
                    $data['fecha'],
                    $docNumeroParaGuardar,
                    $sucursal
                );

                if ($resultado !== null) {
                    $erp[] = $resultado;
                }
            }
        }

        return response()->json([
            'message' => "Hora ordinaria agregada a {$creados} empleado(s) correctamente.",
            'empleados_actualizados' => $creados,
            'minutos' => $data['minutos_total'],
            'tiempo_texto' => VinetaRegistro::minutosATiempoTexto($data['minutos_total']),
            'erp' => $erp,
        ], 201);
    }


    /**
     * Empuja al ERP las horas ordinarias del empleado para un documento.
     *
     * El ERP queda con el TOTAL de horas ordinarias del empleado en ese
     * documento (se fija, no se suma), repartido entre sus filas. Solo aplica
     * cuando el documento esta en modo "por hora" (AL DIA): en los documentos
     * por tarea las horas van en cada vineta.
     *
     * Devuelve null cuando no hay nada que sincronizar.
     */
    private function sincronizarHorasOrdinarias(
        Empleado $empleado,
        string $fecha,
        ?string $documento,
        ?int $sucursal = null,
        bool $dryRun = false
    ): ?array {
        $documento = trim((string) $documento);

        if ($documento === '' || ! Schema::hasTable('empleado_horas_ordinarias')) {
            return null;
        }

        $query = EmpleadoHoraOrdinaria::query()
            ->where('empleado_codigo', $empleado->codigo)
            ->whereDate('fecha', $fecha);

        if (Schema::hasColumn('empleado_horas_ordinarias', 'documento_numero')) {
            $query->where(function ($sub) use ($documento) {
                $sub->where('documento_numero', $documento)->orWhereNull('documento_numero');
            });
        }

        $minutos = (int) $query->sum('minutos');

        $registros = VinetaRegistro::query()
            ->where('empleado_codigo', $empleado->codigo)
            ->where('documento_numero', $documento)
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->when($sucursal !== null, fn ($q) => $q->where('sucursal', $sucursal))
            ->get();

        if ($registros->isEmpty()
            || ! $registros->contains(fn (VinetaRegistro $r) => $r->esPorHoraOrdinario())) {
            return null;
        }

        $horas = round($minutos / 60, 2);

        $resultado = app(\App\Services\ErpApiService::class)->fijarHorasEmpleadoDocumento(
            (string) $empleado->codigo,
            $documento,
            $horas,
            $sucursal,
            $dryRun
        );

        return array_merge($resultado, [
            'documento' => $documento,
            'empleado' => $empleado->codigo,
            'minutos' => $minutos,
            'horas' => $horas,
        ]);
    }

    /**
     * Reparte $totalMinutes entre los registros proporcionalmente a sus puros.
     *
     * Trabaja en cuartos de hora (15 min): todos los valores quedan en
     * multiplos de 0.25 h (0.25, 0.5, 0.75, 1, 1.25, 1.5, ...). El minimo es
     * 1 cuarto (0.25 h); la diferencia se resta a la viñeta con mas cuartos,
     * de modo que la suma total no cambie.
     *
     * @param  iterable<VinetaRegistro>  $registros
     * @return array<int, int> minutos por indice (mismo orden que $registros)
     */
    private function repartirMinutosPorPuros(iterable $registros, int $totalMinutes): array
    {
        $registros = collect($registros)->values();
        $count = $registros->count();

        if ($count === 0) {
            return [];
        }

        // Se reparte EXACTAMENTE lo pedido, en MINUTOS enteros (no en cuartos):
        // asi ninguna viñeta queda en 0 y el total no sube ni baja.
        $totalMin = max(0, $totalMinutes);

        $puros = $registros
            ->map(fn (VinetaRegistro $r) => max(0, (int) ($r->cantidad_puros ?? 0)))
            ->all();
        $totalPuros = array_sum($puros);

        $floors = [];
        $rems = [];
        $asignado = 0;

        for ($i = 0; $i < $count; $i++) {
            $exact = $totalPuros > 0
                ? ($puros[$i] / $totalPuros) * $totalMin
                : $totalMin / $count;
            $floor = (int) floor($exact);
            $floors[$i] = $floor;
            $rems[$i] = $exact - $floor;
            $asignado += $floor;
        }

        $sobra = $totalMin - $asignado;
        $orden = range(0, $count - 1);
        usort($orden, function ($a, $b) use ($rems) {
            if ($rems[$a] == $rems[$b]) {
                return $a <=> $b;
            }

            return $rems[$b] <=> $rems[$a];
        });
        foreach ($orden as $i) {
            if ($sobra <= 0) {
                break;
            }
            $floors[$i]++;
            $sobra--;
        }

        // Que ninguna quede en 0: se le quita 1 minuto a la que mas tiene.
        // (Si no alcanza, el total sube lo minimo; pero nunca se pasa de lo pedido.)
        foreach ($floors as $i => $q) {
            if ($q > 0) {
                continue;
            }

            $maxIdx = -1;
            $maxQ = 1;

            foreach ($floors as $j => $v) {
                if ($v > $maxQ) {
                    $maxQ = $v;
                    $maxIdx = $j;
                }
            }

            if ($maxIdx >= 0) {
                $floors[$maxIdx]--;
                $floors[$i] = 1;
            }
        }

        return $floors;
    }

    /** @return Collection<int, VinetaRegistro> */
    private function registrosTareaEmpleado(Empleado $empleado, string $fecha, ?int $sucursal = null, bool $incluirPorHora = false): Collection
    {
        return VinetaRegistro::query()
            ->where('empleado_codigo', $empleado->codigo)
            ->whereDate('fecha_registro', $fecha)
            ->where('estado', VinetaRegistro::ESTADO_ACTIVO)
            ->when($sucursal !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal', $sucursal)->orWhereNull('sucursal')))
            ->orderBy('fecha_registro')
            ->orderBy('hora_registro')
            ->orderBy('id')
            ->get()
            // $incluirPorHora: el "Aplicar" del ERP tambien sirve para gente
            // AL DIA, cuyas vinetas son por hora (sus horas vienen de las horas
            // ordinarias). Sin esto no encontraba registros y no mandaba nada.
            ->filter(fn (VinetaRegistro $registro) => $incluirPorHora || ! $registro->esPorHoraOrdinario())
            ->values();
    }

    private function grupoProduccionEmpleado(Empleado $empleado, Collection $registros): ?string
    {
        $codigoTrim = trim((string) $empleado->codigo);
        if ($codigoTrim === '8219' || $codigoTrim === '8217') {
            return 'rezago';
        }

        $grupoPuesto = EmployeeProductionGroup::fromCargo($empleado->cargo, $codigoTrim);
        if ($grupoPuesto !== null && in_array($grupoPuesto, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true)) {
            return $grupoPuesto;
        }

        return $registros
            ->map(fn (VinetaRegistro $registro) => $this->grupoActividadRegistro($registro))
            ->first(fn (?string $grupo) => $grupo !== null && in_array($grupo, ['rezago', 'anillado', 'llenado', 'limpieza', 'prensado', 'rolado'], true));
    }

    /**
     * @param  Collection<int, VinetaRegistro>  $registros
     * @param  Collection<string, Empleado>  $empleados
     * @return Collection<string, string>
     */
    private function gruposProduccionEmpleados(Collection $registros, Collection $empleados): Collection
    {
        return $registros
            ->groupBy(fn (VinetaRegistro $registro) => trim((string) $registro->empleado_codigo))
            ->map(function (Collection $items, string $codigo) use ($empleados) {
                $empleado = $empleados->get($codigo);

                return $empleado instanceof Empleado
                    ? $this->grupoProduccionEmpleado($empleado, $items)
                    : null;
            })
            ->filter();
    }

    /** @param Collection<int, VinetaRegistro> $registros */
    private function jornadaLaboralPayload(Collection $registros): ?array
    {
        $minutos = (int) $registros->sum(fn (VinetaRegistro $registro) => (int) ($registro->minutos_trabajados ?? 0));

        if ($minutos <= 0) {
            return null;
        }

        return [
            'message' => 'Jornada laboral distribuida.',
            'registros_actualizados' => $registros->count(),
            'minutos_distribuidos' => $minutos,
            'tiempo_distribuido_texto' => VinetaRegistro::minutosATiempoTexto($minutos),
        ];
    }

    /** @param Collection<int, VinetaRegistro> $registros */
    private function resumenRegistrosPayload(Collection $registros, int $minutosOrdinarios): array
    {
        $minutosVinetas = (int) $registros->sum(
            fn (VinetaRegistro $registro) => $registro->esPorHoraOrdinario()
                ? 0
                : (int) ($registro->minutos_trabajados ?? 0)
        );

        return $this->resumenPayload(
            $minutosVinetas,
            $minutosOrdinarios,
            $registros->count(),
            (int) $registros->sum('cantidad_puros'),
            (int) $registros->sum(fn (VinetaRegistro $registro) => $registro->total_actividades)
        );
    }

    private function resumenPayload(
        int $minutosVinetas,
        int $minutosOrdinarios,
        int $totalVinetas,
        int $totalPuros,
        int $totalActividades
    ): array {
        $total = $minutosVinetas + $minutosOrdinarios;
        $faltante = max($this->metaDiariaMinutos - $total, 0);

        return [
            'meta_minutos' => $this->metaDiariaMinutos,
            'meta_texto' => VinetaRegistro::minutosATiempoTexto($this->metaDiariaMinutos),
            'total_vinetas' => $totalVinetas,
            'total_puros' => $totalPuros,
            'total_actividades' => $totalActividades,
            'minutos_vinetas' => $minutosVinetas,
            'tiempo_vinetas_texto' => VinetaRegistro::minutosATiempoTexto($minutosVinetas),
            'minutos_cajones' => $minutosVinetas,
            'tiempo_cajones_texto' => VinetaRegistro::minutosATiempoTexto($minutosVinetas),
            'minutos_ordinarios' => $minutosOrdinarios,
            'tiempo_ordinario_texto' => VinetaRegistro::minutosATiempoTexto($minutosOrdinarios),
            'total_minutos' => $total,
            'total_texto' => VinetaRegistro::minutosATiempoTexto($total),
            'faltante_minutos' => $faltante,
            'faltante_texto' => VinetaRegistro::minutosATiempoTexto($faltante),
            'completado' => $total >= $this->metaDiariaMinutos,
            'porcentaje' => $this->metaDiariaMinutos > 0
                ? min(round(($total / $this->metaDiariaMinutos) * 100, 1), 100)
                : 0,
        ];
    }

    private function grupoActividadRegistro(VinetaRegistro $registro): ?string
    {
        $texto = implode(' ', array_filter([
            $registro->actividad_nombre,
            $registro->actividad_tipo_empaque,
            $registro->actividad_codigo,
        ], fn ($valor) => trim((string) $valor) !== ''));
        $texto = Str::ascii(Str::lower(trim($texto)));
        $texto = preg_replace('/[^a-z0-9]+/', ' ', $texto) ?? $texto;

        // Grupos por codigo EXACTO de actividad: 1 = Prensado, 171 = Rolado Empaque
        $codigoExacto = trim((string) $registro->actividad_codigo);

        if ($codigoExacto === '1') {
            return 'prensado';
        }

        if ($codigoExacto === '171') {
            return 'rolado';
        }

        if (str_contains($texto, 'rezag') || str_contains($texto, 'rezad') || str_contains($texto, 'resag')) {
            return 'rezago';
        }

        if (
            str_contains($texto, 'anill')
            || str_contains($texto, 'anil')
            || str_contains($texto, 'celof')
            || str_contains($texto, 'sello')
            || str_contains($texto, 'sell')
            || str_contains($texto, 'esponj')
            || str_contains($texto, 'lamina')
        ) {
            return 'anillado';
        }

        if (
            str_contains($texto, 'llenad')
            || str_contains($texto, 'petaca')
            || str_contains($texto, 'sampler')
            || (str_contains($texto, 'paquete') && str_contains($texto, 'tubo'))
        ) {
            return 'llenado';
        }

        if (
            str_contains($texto, 'limpia')
            || str_contains($texto, 'limpiad')
            || str_contains($texto, 'limpi')
        ) {
            return 'limpieza';
        }

        return null;
    }

    private function validatedHoraData(Request $request): array
    {
        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'horas' => ['nullable', 'integer', 'min:0', 'max:'.intdiv($this->metaDiariaMinutos, 60)],
            'minutos' => ['nullable', 'integer', 'min:0', 'max:'.$this->metaDiariaMinutos],
            'observacion' => ['required', 'string', 'max:1000'],
        ]);

        $hasHoras = $request->has('horas') && $request->input('horas') !== null && $request->input('horas') !== '';
        $horas = (int) ($data['horas'] ?? 0);
        $minutosInput = (int) ($data['minutos'] ?? 0);

        if ($hasHoras && $minutosInput > 59 && $horas > 0) {
            throw ValidationException::withMessages([
                'minutos' => 'Cuando ingresas horas, los minutos deben estar entre 0 y 59.',
            ]);
        }

        $minutosTotal = $hasHoras && $minutosInput <= 59
            ? ($horas * 60) + $minutosInput
            : $minutosInput;

        if ($minutosTotal <= 0 || $minutosTotal > $this->metaDiariaMinutos) {
            throw ValidationException::withMessages([
                'minutos' => 'Ingresa un tiempo entre 1 minuto y '.VinetaRegistro::minutosATiempoTexto($this->metaDiariaMinutos).'.',
            ]);
        }

        $data['minutos_total'] = $minutosTotal;

        return $data;
    }

    private function validatedJornadaData(Request $request): array
    {
        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'grupo' => ['nullable', 'string', 'max:50'],
            'horas' => ['nullable', 'integer', 'min:0', 'max:'.intdiv($this->metaDiariaMinutos, 60)],
            'minutos' => ['nullable', 'integer', 'min:0', 'max:'.$this->metaDiariaMinutos],
        ]);

        $hasHoras = $request->has('horas') && $request->input('horas') !== null && $request->input('horas') !== '';
        $horas = (int) ($data['horas'] ?? 0);
        $minutosInput = (int) ($data['minutos'] ?? 0);

        if ($hasHoras && $minutosInput > 59 && $horas > 0) {
            throw ValidationException::withMessages([
                'minutos' => 'Cuando ingresas horas, los minutos deben estar entre 0 y 59.',
            ]);
        }

        $minutosTotal = $hasHoras && $minutosInput <= 59
            ? ($horas * 60) + $minutosInput
            : $minutosInput;

        if ($minutosTotal <= 0 || $minutosTotal > $this->metaDiariaMinutos) {
            throw ValidationException::withMessages([
                'minutos' => 'Ingresa una jornada entre 1 minuto y '.VinetaRegistro::minutosATiempoTexto($this->metaDiariaMinutos).'.',
            ]);
        }

        $data['minutos_total'] = $minutosTotal;

        return $data;
    }

    private function cajonPayload(VinetaRegistro $registro): array
    {
        $porHora = $registro->esPorHoraOrdinario();

        return [
            'id' => $registro->id,
            'vineta' => $registro->vineta_api_id ? 'ID '.$registro->vineta_api_id : $registro->codigo_vineta,
            'actividad' => $registro->actividad_nombre,
            'grupo' => $this->grupoActividadRegistro($registro),
            'documento_numero' => $registro->documento_numero,
            'documento_empaque_id' => $registro->documento_empaque_id,
            'producto' => $registro->producto_nombre,
            'cantidad_puros' => $registro->cantidad_puros,
            'cantidad_actividades' => $registro->cantidadActividadesValor(),
            'total_actividades' => $registro->total_actividades,
            'modo_registro' => $registro->modoRegistro(),
            'por_hora' => $porHora,
            'minutos' => $porHora ? null : (int) ($registro->minutos_trabajados ?? 0),
            'tiempo_texto' => $registro->tiempoTrabajadoReporteTexto(),
            'registrado_en_texto' => $registro->fechaHoraRegistroTexto(),
        ];
    }

    private function horaPayload(EmpleadoHoraOrdinaria $hora): array
    {
        $minutos = (int) ($hora->minutos ?? 0);

        return [
            'id' => $hora->id,
            'fecha' => $hora->fecha?->format('Y-m-d'),
            'documento_numero' => $hora->documento_numero,
            'documento_empaque_id' => $hora->documento_empaque_id,
            'minutos' => $minutos,
            'horas' => intdiv($minutos, 60),
            'minutos_resto' => $minutos % 60,
            'tiempo_texto' => VinetaRegistro::minutosATiempoTexto($minutos),
            'observacion' => $hora->observacion,
            'registrado_por' => $hora->registrado_por_nombre,
            'created_at_texto' => $hora->created_at?->timezone('America/Tegucigalpa')->format('d/m/Y h:i A'),
        ];
    }

    private function empleadoPayload(Empleado $empleado): array
    {
        return [
            'id' => $empleado->id,
            'codigo' => $empleado->codigo,
            'nombre' => $empleado->nombre,
            'cargo' => $empleado->cargo,
            'area' => $empleado->area,
            'activo' => (bool) $empleado->activo,
        ];
    }
}
