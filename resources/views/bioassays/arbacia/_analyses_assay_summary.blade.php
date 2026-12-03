{{--
    Indicadores del análisis de imágenes de un ensayo, en tarjetas: conteo, revisión, correcciones,
    fallos, tiempos y modelo. Es el cuerpo del modal «Indicadores IA» (_analyses_indicators), que lo
    dibuja al cargar la página y lo reemplaza con assay_summary del endpoint state al abrirse.
    Las cifras vienen de App\Services\ArbaciaAnalysisSummary::forBioassay().
    Variable: $assaySummary.
--}}
@php
    $s = $assaySummary;
    $num = fn ($value, int $decimals) => $value === null ? '—' : \App\Support\NumberFormat::format($value, $decimals);
    $plural = fn (int $n, string $one, string $many) => $n === 1 ? "1 {$one}" : "{$n} {$many}";
    $labels = \App\Services\ArbaciaAnalysisSummary::decisionLabels();
    $add = \App\Models\AnalysisReviewItem::ADD;
    $accept = \App\Models\AnalysisReviewItem::ACCEPT_CANDIDATE;
    $settled = $s['failed_attempts'] - $s['failed']; // intentos fallidos ya reemplazados o anulados
@endphp
@if ($s['registered'] === 0)
    <p class="text-muted mb-0"><i class="bi bi-images me-1" aria-hidden="true"></i>Aún no hay análisis en este bioensayo.</p>
@else
    <div class="row g-3">
        {{-- Conteo --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Conteo (todas las réplicas juntas)</div>
                @if ($s['linked'])
                    <div class="fs-3 fw-bold js-ind-percent">{{ $s['percent'] === null ? '—' : $num($s['percent'], 2) . ' %' }}</div>
                    <div class="small">% de {{ $s['larva_label'] }} · Larva/Total: {{ $s['larva'] }} / {{ $s['total'] }}</div>
                    <div class="small">{{ $plural($s['photos'], 'foto vigente', 'fotos vigentes') }}</div>
                @else
                    <div class="fs-3 fw-bold">{{ $s['photos'] }}</div>
                    <div class="small">{{ $s['photos'] === 1 ? 'foto vigente' : 'fotos vigentes' }}</div>
                @endif
            </div>
        </div>

        {{-- Revisión --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Revisión del operador</div>
                <div class="fs-3 fw-bold js-ind-reviewed">{{ $s['reviewed_percent'] === null ? '—' : $num($s['reviewed_percent'], 2) . ' %' }}</div>
                <div class="small">{{ $s['reviewed'] }} de {{ $plural($s['photos'], 'foto vigente revisada', 'fotos vigentes revisadas') }} ({{ $s['reviewed_with_changes'] }} con cambios, {{ $s['reviewed_without_changes'] }} sin cambios)</div>
                <div class="small">{{ $s['unreviewed'] }} sin revisar</div>
            </div>
        </div>

        {{-- Correcciones --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Detecciones de la IA corregidas</div>
                <div class="fs-3 fw-bold js-ind-corrected">{{ $s['corrected_percent'] === null ? '—' : $num($s['corrected_percent'], 2) . ' %' }}</div>
                <div class="small">{{ $s['corrected'] }} de {{ $plural($s['reviewed_detections'], 'detección de las fotos revisadas', 'detecciones de las fotos revisadas') }}</div>
                <div class="small">
                    @foreach ($s['by_type'] as $action => $type)
                        {{ $labels[$action] }}: {{ $type['count'] }} ({{ $type['percent'] === null ? '—' : $num($type['percent'], 2) . ' %' }})@if (! $loop->last) · @endif
                    @endforeach
                </div>
                <div class="small text-muted mt-1">Aparte, no son detecciones de la IA: {{ $labels[$add] }}: {{ $s['decisions'][$add] }} · {{ $labels[$accept] }}: {{ $s['decisions'][$accept] }}</div>
            </div>
        </div>

        {{-- Fallos --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Fallos y fotos retiradas</div>
                <div class="fs-3 fw-bold js-ind-failed">{{ $s['failed_attempts'] }}</div>
                <div class="small">{{ $s['failed_attempts'] === 1 ? 'análisis fallido' : 'análisis fallidos' }}@if ($settled > 0) ({{ $plural($settled, 'ya reemplazado o anulado', 'ya reemplazados o anulados') }})@endif</div>
                @if ($s['top_failure'])
                    <div class="small text-muted">Causa más frecuente: {{ $s['top_failure']['text'] }} (<code>{{ $s['top_failure']['code'] }}</code>, {{ $s['top_failure']['count'] }})</div>
                @endif
                <div class="small">{{ $plural($s['voided'], 'foto anulada', 'fotos anuladas') }} · {{ $plural($s['replaced'], 'foto reemplazada', 'fotos reemplazadas') }}</div>
            </div>
        </div>

        {{-- Tiempos --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Tiempo de inferencia (media)</div>
                <div class="fs-3 fw-bold js-ind-inference">{{ $num($s['inference_ms']['avg'], 1) }} ms</div>
                <div class="small">Inferencia máxima: {{ $num($s['inference_ms']['max'], 1) }} ms</div>
                <div class="small">Ida y vuelta: media {{ $num($s['round_trip_ms']['avg'], 1) }} ms · máxima {{ $num($s['round_trip_ms']['max'], 1) }} ms</div>
            </div>
        </div>

        {{-- Modelo --}}
        <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-white">
                <div class="small text-muted">Modelo</div>
                @forelse ($s['models'] as $model)
                    <div class="small text-break"><code>{{ $model['file'] }}</code> · huella <code>{{ $model['sha'] }}</code>@if (count($s['models']) > 1) · {{ $plural($model['photos'], 'foto vigente', 'fotos vigentes') }}@endif</div>
                @empty
                    <div class="small text-muted">Sin fotos vigentes</div>
                @endforelse
            </div>
        </div>
    </div>
@endif
