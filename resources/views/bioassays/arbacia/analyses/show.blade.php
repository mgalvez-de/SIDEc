@extends('layouts.app')

{{--
    Detalle de un análisis de imagen (API_larvas). No depende del mapeo de clases:
    muestra todas las clases que devolvió el modelo, sean cuales sean. Los textos usan el nombre de
    config('larvas_api.class_labels') ($classLabel); los atributos que lee el JavaScript, la clase interna.

    La segmentación se ve con zoom y desplazamiento (public/js/arbacia-analysis-viewer.js) y con las
    decisiones de la revisión vigente (public/js/arbacia-analysis-review.js). Si $panel['review_url'] no es
    null (foto vigente y completada, bioensayo modificable), aquí mismo se revisa; si no, solo se ve.
--}}
@php
    $sectionLabel = \App\Support\Navigation::BIOASSAYS[$section][0] ?? $section;
    $rowLabel = \App\Models\ImageAnalysis::rowLabel($section, $analysis->row_key, $record);
    [$statusText, $statusColor] = $analysis->statusLabel();
    $summary = $analysis->summary ?? [];
    $counts = $summary['counts_by_class'] ?? [];
    $complete = $summary['complete_counts_by_class'] ?? [];
    $instances = $analysis->instances ?? [];
    $candidates = $analysis->candidates ?? [];
    $hasViewer = $analysis->summary !== null && $analysis->image_width && $analysis->image_height;
    $classes = $hasViewer ? $analysis->modelClasses() : [];
    $larvaClass = \App\Models\ImageAnalysis::SECTIONS[$section]['larva_class'] ?? null;
    $classLabel = fn (string $class) => \App\Models\ImageAnalysis::classLabel($class);
    $reviewUrl = $panel['review_url'];
    $currentReview = $reviews->first();
    $reviewData = [
        'imageUrl' => route("$section.analyses.image", $analysis),
        'width' => (int) $analysis->image_width,
        'height' => (int) $analysis->image_height,
        'instances' => $instances,
        'candidates' => $candidates,
        'classes' => $classes,
        'classLabels' => (object) \App\Models\ImageAnalysis::classLabels(),
        'larvaClass' => $larvaClass,
        'reviewUrl' => $reviewUrl,
        'items' => $currentReview
            ? $currentReview->items->map(fn ($item) => $item->only(['action', 'instance_id', 'from_label', 'to_label', 'x', 'y']))->values()
            : [],
        'ai' => $panel['ai'],
        'current' => ['larva' => $panel['larva'], 'total' => $panel['total']],
        'reviews' => $reviews->map(fn ($review) => $review->toPanelArray() + ['reason' => $review->reason])->values(),
    ];
    $fixatives = config('larvas_api.fixatives');
    $num = fn ($value, $decimals = 2) => $value === null ? '—' : \App\Support\NumberFormat::format(round((float) $value, $decimals), $decimals);
    $rawPretty = null;
    if ($analysis->raw_response !== null) {
        $decoded = json_decode($analysis->raw_response, true);
        $rawPretty = $decoded !== null
            ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)
            : $analysis->raw_response;
    }
    arsort($counts);
@endphp

@section('content')
<div class="container-fluid px-4">
    <x-page-header title="Análisis de imagen" icon="bi-camera"
        subtitle="{{ $sectionLabel }} · Muestra {{ optional($record)->sample }} · {{ $rowLabel }}, réplica {{ $analysis->replica }}, foto {{ $analysis->photo_number }}">
        @if ($record)
            <a href="{{ route("$section.edit", $record) }}#analisis-imagenes" class="btn btn-secondary">
                <i class="bi bi-arrow-left me-1"></i>Volver a la planilla
            </a>
        @endif
    </x-page-header>

    {{-- ===== Estado ===== --}}
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <span class="badge bg-{{ $statusColor }} fs-6">{{ $statusText }}</span>
        <span class="text-muted small">Registrado por {{ optional($analysis->performer)->name }} el {{ $analysis->created_at->format('d/m/Y H:i:s') }}</span>
    </div>

    @if ($analysis->status === \App\Models\ImageAnalysis::STATUS_FAILED)
        <div class="alert alert-danger">
            <strong><i class="bi bi-x-octagon me-1"></i>El análisis falló.</strong>
            {{ \App\Services\LarvasApi\LarvasApiException::MESSAGES[$analysis->error_code] ?? '' }}
            <div class="small mt-1">
                Código: <code>{{ $analysis->error_code }}</code>
                @if ($analysis->http_status) · HTTP {{ $analysis->http_status }} @endif
                @if ($analysis->round_trip_ms !== null) · {{ $num($analysis->round_trip_ms, 1) }} ms @endif
            </div>
            <div class="small">Detalle técnico: {{ $analysis->error_message }}</div>
        </div>
    @endif

    @if ($analysis->status === \App\Models\ImageAnalysis::STATUS_SUPERSEDED)
        <div class="alert alert-secondary">
            <i class="bi bi-archive me-1"></i>
            {{ $analysis->voidedText() }} · Motivo: {{ $analysis->void_reason }}
            @if ($analysis->supersededBy)
                <div class="small mt-1">
                    La reemplaza la <a href="{{ route("$section.analyses.show", $analysis->supersededBy) }}">foto {{ $analysis->supersededBy->photo_number }}</a>.
                </div>
            @endif
        </div>
    @endif

    @if ($chain)
        <div class="alert alert-light border small">
            <i class="bi bi-clock-history me-1"></i>Esta foto reemplazó a:
            @foreach ($chain as $previous)
                <a href="{{ route("$section.analyses.show", $previous) }}">foto {{ $previous->photo_number }}</a>
                ({{ $previous->void_reason }})@if (! $loop->last), @endif
            @endforeach
        </div>
    @endif

    <div class="row g-4">
        {{-- ===== Imagen con los polígonos ===== --}}
        <div class="col-xl-8">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white fw-bold"><i class="bi bi-bounding-box me-1"></i>Segmentación</div>
                <div class="card-body">
                    @if ($hasViewer)
                        {{-- Filtros --}}
                        <div class="d-flex flex-wrap gap-3 align-items-center mb-2 small" id="analysisControls">
                            @foreach ($classes as $label)
                                <label class="form-check-label d-inline-flex align-items-center gap-1">
                                    <input type="checkbox" class="form-check-input mt-0 js-class-filter" value="{{ $label }}" checked>
                                    <span class="analysis-swatch" data-label="{{ $label }}"></span>
                                    {{ $classLabel($label) }} ({{ $counts[$label] ?? 0 }})
                                </label>
                            @endforeach
                            @if ($candidates)
                                <label class="form-check form-switch mb-0">
                                    <input type="checkbox" class="form-check-input" id="an_filter_candidates" checked>
                                    <span class="form-check-label">Candidatas ({{ count($candidates) }})</span>
                                </label>
                            @endif
                            <label class="form-check form-switch mb-0">
                                <input type="checkbox" class="form-check-input" id="an_filter_low">
                                <span class="form-check-label">Solo confianza &lt; 0,90</span>
                            </label>
                            <label class="form-check form-switch mb-0">
                                <input type="checkbox" class="form-check-input" id="an_filter_changes">
                                <span class="form-check-label">Solo con cambios</span>
                            </label>
                            <label class="form-check form-switch mb-0">
                                <input type="checkbox" class="form-check-input" id="highlightBorder">
                                <span class="form-check-label">Resaltar los que tocan el borde</span>
                            </label>
                        </div>

                        {{-- Zoom y, si se puede revisar, agregar individuos --}}
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-2" id="an_viewer_tools">
                            <div class="btn-group btn-group-sm" role="group" aria-label="Zoom">
                                <button type="button" class="btn btn-outline-secondary" id="an_zoom_in" aria-label="Acercar">+</button>
                                <button type="button" class="btn btn-outline-secondary" id="an_zoom_out" aria-label="Alejar">−</button>
                                <button type="button" class="btn btn-outline-secondary" id="an_zoom_fit" aria-label="Ajustar la imagen al visor">Ajustar</button>
                            </div>
                            <span class="small text-muted" id="an_zoom_level" aria-live="polite">100 %</span>
                            @if ($reviewUrl)
                                <div class="d-flex flex-wrap gap-1 align-items-center ms-auto js-review-edit">
                                    <button type="button" class="btn btn-sm btn-outline-success" id="an_add" aria-pressed="false"
                                        aria-label="Agregar individuo: cada clic en la imagen pone un punto">
                                        <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Agregar individuo
                                    </button>
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Clase del individuo agregado">
                                        @foreach ($classes as $label)
                                            <button type="button" class="btn btn-outline-secondary js-add-class" data-label="{{ $label }}"
                                                aria-pressed="false" aria-label="Agregar como {{ $classLabel($label) }}">{{ $classLabel($label) }}</button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>

                        <div class="analysis-viewer position-relative border rounded overflow-hidden" id="analysisViewer">
                            <div class="analysis-tooltip position-absolute d-none" role="tooltip"></div>
                            <div class="analysis-bar position-absolute d-none shadow" id="an_bar" role="toolbar" aria-label="Decisión sobre el elemento seleccionado"></div>
                        </div>
                        <p class="small text-muted mt-2 mb-0">
                            Rueda del mouse sobre la imagen: zoom. Arrastrar: desplazar.
                            @if ($reviewUrl) Clic en un individuo: elegir su clase, descartarlo o deshacer. @endif
                            Las candidatas (línea punteada) son detecciones de menor confianza que no se cuentan si no se aceptan.
                        </p>
                        <script type="application/json" id="analysisData">@json($reviewData)</script>
                    @elseif ($analysis->image_path)
                        <img src="{{ route("$section.analyses.image", $analysis) }}" alt="Fotografía original" class="d-block w-100 border rounded">
                    @endif
                </div>
            </div>
        </div>

        {{-- ===== Revisión del operador, conteos y trazabilidad ===== --}}
        <div class="col-xl-4">
            @if ($hasViewer)
                <div class="card shadow-sm border-0 mb-4" id="analysisReview">
                    <div class="card-header bg-white fw-bold"><i class="bi bi-check2-square me-1"></i>Revisión del operador</div>
                    <div class="card-body">
                        @if (! $reviewUrl && $analysis->status === \App\Models\ImageAnalysis::STATUS_COMPLETED)
                            <div class="alert alert-secondary py-2 small">
                                <i class="bi bi-lock-fill me-1"></i>
                                {{ optional($record)->validated_at ? 'Bioensayo validado: la revisión queda en solo lectura.' : 'Solo lectura: no tienes permiso para modificar este bioensayo.' }}
                            </div>
                        @endif

                        <table class="table table-sm mb-2">
                            <thead class="table-light">
                                <tr><th></th><th class="text-end">IA</th><th class="text-end">Revisado</th></tr>
                            </thead>
                            <tbody>
                                @if ($larvaClass)
                                    <tr><th scope="row">Larva ({{ $classLabel($larvaClass) }})</th><td class="text-end">{{ $panel['ai']['larva'] }}</td><td class="text-end" id="rv_larva">{{ $panel['larva'] }}</td></tr>
                                @endif
                                <tr><th scope="row">Total</th><td class="text-end">{{ $panel['ai']['total'] }}</td><td class="text-end" id="rv_total">{{ $panel['total'] }}</td></tr>
                                @if ($larvaClass)
                                    <tr><th scope="row">% de {{ $classLabel($larvaClass) }}</th>
                                        <td class="text-end">{{ $panel['ai']['total'] ? $num($panel['ai']['larva'] / $panel['ai']['total'] * 100, 2) . ' %' : '—' }}</td>
                                        <td class="text-end" id="rv_percent"></td></tr>
                                @endif
                            </tbody>
                        </table>
                        <p class="small text-muted mb-2">Decisiones: <span id="rv_decisions">0</span>
                            <span class="badge bg-warning text-dark ms-1 d-none" id="rv_dirty">Cambios sin guardar</span></p>

                        @if ($reviewUrl)
                            <div class="js-review-edit">
                                <label class="form-label small fw-bold mb-1" for="rv_reason">Motivo</label>
                                <textarea class="form-control form-control-sm" id="rv_reason" rows="2" maxlength="1000"
                                    aria-describedby="rv_reason_help rv_reason_count"></textarea>
                                <div class="invalid-feedback" id="rv_reason_error"></div>
                                <div class="d-flex justify-content-between gap-2 small text-muted mt-1">
                                    <span id="rv_reason_help">Obligatorio si hay decisiones (mínimo 5 caracteres).</span>
                                    <span class="text-nowrap" id="rv_reason_count">0 / 1000</span>
                                </div>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <button type="button" class="btn btn-success btn-sm" id="rv_save">
                                        <i class="bi bi-save me-1" aria-hidden="true"></i>Guardar revisión
                                    </button>
                                    <button type="button" class="btn btn-outline-success btn-sm" id="rv_nochange">
                                        <i class="bi bi-check2 me-1" aria-hidden="true"></i>Revisada sin cambios
                                    </button>
                                </div>
                            </div>
                        @endif
                        <div class="alert d-none" id="rv_message" role="status"></div>
                        <ul class="small text-danger mt-2 mb-0 d-none" id="rv_errors" role="alert"></ul>
                    </div>
                </div>

                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-header bg-white fw-bold"><i class="bi bi-clock-history me-1"></i>Historial de revisiones</div>
                    <p class="small text-muted px-3 py-2 mb-0" id="rv_history_empty">Esta foto no tiene revisiones.</p>
                    <ul class="list-group list-group-flush" id="rv_history"></ul>
                </div>
            @endif

            @if ($analysis->summary)
                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-header bg-white fw-bold"><i class="bi bi-list-ol me-1"></i>Conteos por clase (IA)</div>
                    <div class="card-body p-0">
                        <table class="table table-sm mb-0">
                            <thead class="table-light">
                                <tr><th>Clase</th><th class="text-end">Total</th><th class="text-end" title="Sin contar los que tocan el borde">Completos</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($counts as $label => $count)
                                    <tr class="{{ $count ? '' : 'text-muted' }}">
                                        <td>{{ $classLabel($label) }}</td>
                                        <td class="text-end">{{ $count }}</td>
                                        <td class="text-end">{{ $complete[$label] ?? 0 }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="fw-bold">
                                <tr>
                                    <td>Total</td>
                                    <td class="text-end">{{ $summary['total_instances'] }}</td>
                                    <td class="text-end">{{ $summary['complete_instances'] }}</td>
                                </tr>
                            </tfoot>
                        </table>
                        <p class="small text-muted px-2 py-2 mb-0">
                            {{ $summary['border_touching_instances'] }} instancias tocan el borde de la imagen.
                        </p>
                    </div>
                </div>
            @endif

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white fw-bold"><i class="bi bi-fingerprint me-1"></i>Trazabilidad</div>
                <div class="card-body small">
                    <dl class="row mb-0 analysis-dl">
                        <dt class="col-5">ID del análisis</dt><dd class="col-7"><code>{{ $analysis->uuid }}</code></dd>
                        <dt class="col-5">Imagen original</dt><dd class="col-7">{{ $analysis->image_original_name }}<br>
                            {{ $analysis->image_width ?? '?' }} × {{ $analysis->image_height ?? '?' }} px · {{ $num($analysis->image_size_bytes / 1048576, 2) }} MB · {{ $analysis->image_mime }}</dd>
                        <dt class="col-5">SHA-256 imagen</dt><dd class="col-7"><code class="text-break">{{ $analysis->image_sha256 }}</code></dd>
                        <dt class="col-5">Captura</dt><dd class="col-7">{{ optional($analysis->captured_at)->format('d/m/Y H:i') ?? '—' }} · {{ $fixatives[$analysis->fixative] ?? $analysis->fixative }}</dd>
                        <dt class="col-5">Microscopio</dt><dd class="col-7">{{ optional($analysis->microscope)->label() }}</dd>
                        <dt class="col-5">Cámara</dt><dd class="col-7">{{ optional($analysis->camera)->label() }}</dd>
                        <dt class="col-5">Aumento</dt><dd class="col-7">{{ $analysis->magnification }}</dd>
                        <dt class="col-5">Config. óptica</dt><dd class="col-7">{{ optional($analysis->opticalConfiguration)->label() ?? '—' }}
                            @if ($analysis->um_per_px) · {{ $num($analysis->um_per_px, 4) }} µm/px @endif</dd>
                        @if ($analysis->summary)
                            <dt class="col-5">Modelo</dt><dd class="col-7">{{ $analysis->model_file }}</dd>
                            <dt class="col-5">SHA-256 modelo</dt><dd class="col-7"><code class="text-break">{{ $analysis->model_sha256 }}</code></dd>
                            <dt class="col-5">API</dt><dd class="col-7">v{{ $analysis->api_version }} · request <code>{{ $analysis->api_request_id }}</code></dd>
                            <dt class="col-5">Hora de la API (UTC)</dt><dd class="col-7">{{ $analysis->api_timestamp_utc }}</dd>
                            @php
                                // Umbral por clase si la respuesta lo trae (API 0.6.0); si no, el conf único
                                $thresholds = collect($analysis->classConfThresholds())
                                    ->map(fn ($conf, $class) => \App\Models\ImageAnalysis::classLabel($class) . ' ' . $num($conf, 2));
                            @endphp
                            <dt class="col-5">Parámetros</dt><dd class="col-7">{{ $thresholds->isNotEmpty() ? 'conf por clase: ' . $thresholds->implode(', ') : 'conf ' . $num($analysis->conf, 2) }} · iou {{ $num($analysis->iou, 2) }} · imgsz {{ $analysis->api_imgsz }}</dd>
                            <dt class="col-5">Tiempos</dt><dd class="col-7">inferencia {{ $num($analysis->inference_time_ms, 1) }} ms · total {{ $num($analysis->round_trip_ms, 1) }} ms</dd>
                        @endif
                        @if ($analysis->response_sha256)
                            <dt class="col-5">SHA-256 respuesta</dt><dd class="col-7"><code class="text-break">{{ $analysis->response_sha256 }}</code></dd>
                        @endif
                    </dl>
                </div>
            </div>
        </div>
    </div>

    {{-- ===== Instancias y respuesta cruda ===== --}}
    @if ($instances)
        <div class="card shadow-sm border-0 mt-4">
            <div class="card-header bg-white">
                <a class="fw-bold text-decoration-none" data-bs-toggle="collapse" href="#analysisInstancesTable" role="button" aria-expanded="false">
                    <i class="bi bi-table me-1"></i>Instancias detectadas ({{ count($instances) }})
                </a>
            </div>
            <div class="collapse" id="analysisInstancesTable">
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th>#</th><th>Clase</th><th class="text-end">Confianza</th><th>Borde</th>
                                <th class="text-end">Área (px)</th><th class="text-end">Perímetro (px)</th><th class="text-end">Circularidad</th>
                                <th class="text-end">Solidez</th><th class="text-end">Razón de aspecto</th><th class="text-end">Eje mayor (px)</th>
                                <th class="text-end">Área (µm²)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($instances as $instance)
                                @php $m = $instance['morphometry'] ?? []; @endphp
                                <tr>
                                    <td>{{ $instance['instance_id'] }}</td>
                                    <td>{{ $classLabel($instance['label']) }}</td>
                                    <td class="text-end">{{ $num($instance['confidence'], 3) }}</td>
                                    <td>{{ $instance['touching_border'] ? 'Sí' : 'No' }}</td>
                                    <td class="text-end">{{ $num($m['area_px'] ?? null, 1) }}</td>
                                    <td class="text-end">{{ $num($m['perimeter_px'] ?? null, 1) }}</td>
                                    <td class="text-end">{{ $num($m['circularity'] ?? null, 3) }}</td>
                                    <td class="text-end">{{ $num($m['solidity'] ?? null, 3) }}</td>
                                    <td class="text-end">{{ $num($m['aspect_ratio'] ?? null, 2) }}</td>
                                    <td class="text-end">{{ $num($m['major_axis_px'] ?? null, 1) }}</td>
                                    <td class="text-end">{{ $num($m['area_um2'] ?? null, 1) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    @if ($rawPretty !== null)
        <div class="card shadow-sm border-0 mt-4 mb-5">
            <div class="card-header bg-white">
                <a class="fw-bold text-decoration-none" data-bs-toggle="collapse" href="#analysisRaw" role="button" aria-expanded="false">
                    <i class="bi bi-braces me-1"></i>Respuesta API (JSON)
                </a>
                {{-- <span class="small text-muted ms-2">(formateada para lectura; el SHA-256 corresponde a los bytes originales guardados)</span> --}}
            </div>
            <div class="collapse" id="analysisRaw">
                <pre class="small mb-0 p-3 bg-light" style="max-height: 480px; overflow: auto;">{{ $rawPretty }}</pre>
            </div>
        </div>
    @endif
</div>
@endsection

@push('styles')
<style>
    /* Visor: la imagen y las formas viven en el SVG; el zoom cambia su viewBox */
    .analysis-viewer { background: #212529; cursor: grab; user-select: none; touch-action: none; }
    .analysis-viewer.is-dragging { cursor: grabbing; }
    .analysis-viewer.is-adding { cursor: crosshair; }
    .analysis-viewer .analysis-svg { display: block; width: 100%; height: 100%; }
    .analysis-viewer svg polygon, .analysis-viewer svg rect, .analysis-viewer svg line, .analysis-viewer svg circle { vector-effect: non-scaling-stroke; }
    .analysis-viewer svg polygon, .analysis-viewer svg rect { stroke-width: 2; fill-opacity: .18; cursor: pointer; }
    .analysis-viewer svg g:hover polygon, .analysis-viewer svg g:hover rect { fill-opacity: .4; stroke-width: 3; }
    .analysis-viewer svg rect.an-box { stroke-dasharray: 4 3; }
    /* Estados de la revisión */
    .analysis-viewer svg g.is-pending polygon, .analysis-viewer svg g.is-pending rect { stroke-dasharray: 5 4; fill-opacity: .06; opacity: .75; }
    .analysis-viewer svg g.is-discarded polygon, .analysis-viewer svg g.is-discarded rect { stroke-dasharray: 3 3; fill-opacity: .1; }
    .analysis-viewer svg line.an-strike { stroke: #adb5bd; stroke-width: 2; pointer-events: none; }
    .analysis-viewer svg circle.an-mark { stroke-width: 3; pointer-events: none; }
    .analysis-viewer svg circle.an-dot { stroke-width: 2; fill-opacity: .9; cursor: pointer; }
    .analysis-viewer svg g.is-selected polygon, .analysis-viewer svg g.is-selected rect, .analysis-viewer svg g.is-selected circle.an-dot { stroke: #ffc107 !important; stroke-width: 4; fill-opacity: .35; }
    .analysis-viewer svg g.is-error polygon, .analysis-viewer svg g.is-error rect, .analysis-viewer svg g.is-error circle.an-dot { stroke: #dc3545 !important; stroke-width: 4; }
    .analysis-viewer.highlight-border svg g[data-border="0"] { opacity: .35; }
    .analysis-viewer.highlight-border svg g[data-border="1"] polygon,
    .analysis-viewer.highlight-border svg g[data-border="1"] rect { stroke: #dc3545 !important; stroke-dasharray: 6 4; stroke-width: 3; }
    .analysis-bar { background: #fff; border-radius: .4rem; padding: .4rem .5rem; z-index: 6; max-width: 320px; cursor: default; }
    .analysis-tooltip { background: rgba(33, 37, 41, .92); color: #fff; font-size: .78rem; padding: .4rem .6rem; border-radius: .35rem;
        pointer-events: none; z-index: 5; max-width: 260px; line-height: 1.35; }
    .analysis-swatch { display: inline-block; width: .85rem; height: .85rem; border-radius: .2rem; }
    .analysis-dl dt { font-weight: 600; }
    .analysis-dl dd { margin-bottom: .35rem; }
</style>
@endpush

@push('scripts')
    <script src="{{ asset('js/arbacia-analysis-viewer.js') . '?v=' . filemtime(public_path('js/arbacia-analysis-viewer.js')) }}"></script>
    <script src="{{ asset('js/arbacia-analysis-review.js') . '?v=' . filemtime(public_path('js/arbacia-analysis-review.js')) }}"></script>
@endpush
