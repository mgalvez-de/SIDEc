{{--
    Botón «Indicadores IA» y su modal, arriba de la planilla. Uso:
    @include('bioassays.arbacia._analyses_indicators', ['bioassay' => $arbacia_larval_stage, 'section' => 'arbacia-larval-stage'])

    El cuerpo del modal es _analyses_assay_summary, dibujado al cargar la página. Al abrirse, el modal pide
    el estado del análisis de imágenes (endpoint state, el mismo del panel) y reemplaza el cuerpo con su
    assay_summary, para mostrar lo subido o revisado después de cargar la página. Si la consulta falla,
    deja lo que había y muestra un aviso.
--}}
<div class="text-center mb-4 d-print-none">
    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#analysisIndicatorsModal">
        <i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i>Indicadores IA
    </button>
</div>

<div class="modal fade d-print-none" id="analysisIndicatorsModal" tabindex="-1" aria-labelledby="analysisIndicatorsTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-pink-subtle">
                <h5 class="modal-title" id="analysisIndicatorsTitle">
                    <i class="bi bi-bar-chart-line me-2" aria-hidden="true"></i>Indicadores del análisis con IA de este ensayo
                </h5>
                <div class="spinner-border spinner-border-sm text-secondary ms-3 d-none" role="status" id="ind_loading">
                    <span class="visually-hidden">Actualizando…</span>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body bg-light">
                <div class="alert alert-warning py-2 small d-none" id="ind_error" role="alert">
                    No se pudieron actualizar las cifras; se muestran las de cuando se cargó la página.
                </div>
                <div id="ind_body">
                    @include('bioassays.arbacia._analyses_assay_summary', [
                        'assaySummary' => app(\App\Services\ArbaciaAnalysisSummary::class)->forBioassay($bioassay),
                    ])
                </div>
            </div>
            {{-- Descarga de los conteos por réplica: Supervisor y Jefe de Área, si el ensayo tiene fotos vigentes --}}
            @if (auth()->user()->hasAnyRole(\App\Models\User::ADMIN_ROLES) && \App\Models\ImageAnalysis::forBioassay($bioassay)->current()->exists())
                <div class="modal-footer justify-content-between">
                    <small class="text-muted">Conteos por réplica para comparar con el conteo manual (sin nombres de archivo ni datos de clientes).</small>
                    <a href="{{ route("$section.analyses.csv", $bioassay) }}" class="btn btn-outline-success btn-sm" id="ind_csv">
                        <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>Descargar CSV
                    </a>
                </div>
            @endif
        </div>
    </div>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('analysisIndicatorsModal');
    const body = document.getElementById('ind_body');
    const loading = document.getElementById('ind_loading');
    const error = document.getElementById('ind_error');
    const stateUrl = @json(route("$section.analyses.state", $bioassay));

    modal.addEventListener('show.bs.modal', async () => {
        loading.classList.remove('d-none');
        error.classList.add('d-none');
        try {
            const response = await fetch(stateUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            const data = response.ok ? await response.json() : null;
            if (!data || typeof data.assay_summary !== 'string') throw new Error('Respuesta sin assay_summary');
            body.innerHTML = data.assay_summary;
        } catch (e) {
            error.classList.remove('d-none');
        } finally {
            loading.classList.add('d-none');
        }
    });
});
</script>
@endpush
