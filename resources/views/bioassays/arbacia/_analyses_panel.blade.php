{{--
    Análisis de imágenes con API_larvas, común a las 2 planillas de Arbacia. Uso:
    @include('bioassays.arbacia._analyses_panel', ['bioassay' => $arbacia_larval_stage, 'section' => 'arbacia-larval-stage'])

    Cada réplica se trabaja en un panel lateral (offcanvas) que se abre desde el botón de cámara junto a la
    réplica en la planilla o desde el resumen de abajo. Ahí se suben varias fotos (el navegador las envía
    de a una), se reemplazan o se anulan, y todo se actualiza sin recargar la página. Cada réplica acepta
    fotos hasta llegar a la meta de individuos. En las planillas con larva_class, el servidor escribe los
    conteos de cada réplica en la planilla y aquí esas celdas quedan de solo lectura.
    Cada foto vigente muestra si fue revisada por el operador; «Revisar» abre su detalle en otra pestaña y,
    al volver a esta, el panel pide el estado al servidor y se pone al día sin recargar.
--}}
@php
    $panelConfig = \App\Models\ImageAnalysis::SECTIONS[$section];
    $sheetLinked = isset($panelConfig['larva_class']);
    // Nombre que se muestra para la clase que cuenta como larva (config larvas_api.class_labels)
    $larvaLabel = $sheetLinked ? \App\Models\ImageAnalysis::classLabel($panelConfig['larva_class']) : null;
    $replicaCounts = app(\App\Services\ArbaciaReplicaCounts::class);
    $replicaTotals = $replicaCounts->totals($bioassay);
    $target = $replicaCounts->target();

    $canAnalyze = auth()->user()->can('update', $bioassay);
    $photosByReplica = \App\Models\ImageAnalysis::forPanel($bioassay, $section, $canAnalyze)
        ->groupBy(fn ($photo) => $photo['row_key'] . '|' . $photo['replica']);
    $rowLabels = collect($panelConfig['rows'])
        ->mapWithKeys(fn ($rowKey) => [$rowKey => \App\Models\ImageAnalysis::rowLabel($section, $rowKey, $bioassay)]);

    $microscopes = \App\Models\Equipment::active()->ofType('microscope')->orderBy('code')->get();
    $cameras = \App\Models\Equipment::active()->ofType('camera')->orderBy('code')->get();
    $opticals = \App\Models\OpticalConfiguration::active()->orderBy('code')->get();
    $fixatives = config('larvas_api.fixatives');
    $canUpload = $canAnalyze && $microscopes->isNotEmpty() && $cameras->isNotEmpty();

    // Equipo, aumento, fijador y configuración óptica de la última foto del bioensayo
    $prefill = \App\Models\ImageAnalysis::forBioassay($bioassay)->latest('id')->first();
@endphp

{{-- ===== Resumen por fila y réplica ===== --}}
<div class="card mb-4 shadow-sm border-0 d-print-none" id="analisis-imagenes" style="border-radius: 10px;">
    <div class="card-header bg-pink-subtle text-dark"
        style="font-size: 1.3rem; font-weight: 500; border-top-left-radius: 10px; border-top-right-radius: 10px;">
        <i class="bi bi-camera me-2"></i>Análisis de imágenes (IA)
    </div>
    <div class="card-body bg-light p-3">
        <p class="small text-muted mb-3">
            Cada foto se analiza con API_larvas y queda registrada con su huella SHA-256, el equipo usado y la versión del modelo.
            Para subir, reemplazar o anular fotos, usa el botón <i class="bi bi-camera" aria-label="de cámara"></i> junto a cada réplica de la planilla.
        </p>

        <p class="text-muted mb-0 {{ $photosByReplica->isEmpty() ? '' : 'd-none' }}" id="an_summary_empty">
            <i class="bi bi-images me-1"></i>Aún no hay fotos analizadas en este bioensayo.
        </p>
        <div class="table-responsive {{ $photosByReplica->isEmpty() ? 'd-none' : '' }}" id="an_summary">
            <table class="table table-sm table-bordered bg-white align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Fila · réplica</th>
                        <th scope="col" class="text-center">Fotos vigentes</th>
                        @if ($sheetLinked)
                            <th scope="col" class="text-center">Larva/Total</th>
                            <th scope="col">Avance</th>
                        @endif
                        <th scope="col"><span class="visually-hidden">Acciones</span></th>
                    </tr>
                </thead>
                <tbody id="an_summary_body">
                    @foreach ($photosByReplica as $key => $photos)
                        @php
                            [$rowKey, $replica] = explode('|', $key);
                            $totals = $replicaCounts->replica($replicaTotals, $rowKey, (int) $replica);
                        @endphp
                        @include('bioassays.arbacia._analyses_summary_row', [
                            'key' => $key,
                            'order' => array_search($rowKey, $panelConfig['rows'], true) * 10 + (int) $replica,
                            'rowKey' => $rowKey,
                            'replica' => (int) $replica,
                            'label' => $rowLabels[$rowKey] . ' · Réplica ' . $replica,
                            'current' => $photos->where('status', \App\Models\ImageAnalysis::STATUS_COMPLETED)->count(),
                            'reviewed' => $totals['reviewed'],
                            'larva' => $totals['larva'],
                            'total' => $totals['total'],
                        ])
                    @endforeach
                </tbody>
            </table>
            <template id="an_summary_template">
                @include('bioassays.arbacia._analyses_summary_row', [
                    'key' => '', 'order' => 0, 'rowKey' => '', 'replica' => 0, 'label' => '', 'current' => 0, 'reviewed' => 0, 'larva' => 0, 'total' => 0,
                ])
            </template>
        </div>
    </div>
</div>

{{-- ===== Panel lateral de una réplica (uno solo, reutilizado) ===== --}}
<div class="offcanvas offcanvas-end d-print-none" tabindex="-1" id="analysisOffcanvas"
    data-bs-backdrop="false" data-bs-scroll="true" aria-labelledby="an_title">
    <div class="offcanvas-header bg-pink-subtle align-items-start">
        <div class="flex-grow-1 me-2">
            <h5 class="offcanvas-title mb-1" id="an_title"></h5>
            @if ($sheetLinked)
                <div class="progress mb-1" role="progressbar" aria-label="Avance de la réplica" aria-valuemin="0"
                    aria-valuemax="{{ $target }}" id="an_progress" style="height: 8px;">
                    <div class="progress-bar"></div>
                </div>
                <div class="small" id="an_progress_text"></div>
            @endif
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Cerrar"></button>
    </div>
    <div class="offcanvas-body">
        {{-- Avisos --}}
        @if (! $canAnalyze)
            <div class="alert alert-secondary py-2 small">
                <i class="bi bi-lock-fill me-1"></i>Bioensayo validado: no se pueden agregar, reemplazar ni anular fotos.
            </div>
        @elseif (! $canUpload)
            <div class="alert alert-warning py-2 small">
                <i class="bi bi-exclamation-triangle me-1"></i>
                Para analizar fotos hay que registrar al menos un microscopio y una cámara operativos.
                @if (auth()->user()->hasAnyRole(\App\Models\User::ADMIN_ROLES))
                    Regístralos en <a href="{{ route('equipment.index') }}">Equipos y calibraciones</a>.
                @else
                    Pídeselo al Supervisor o al Jefe de Área.
                @endif
            </div>
        @endif

        @if ($canUpload)
            <div class="alert alert-warning py-2 small d-none" id="an_manual" role="status"></div>

            <form method="POST" enctype="multipart/form-data" action="{{ route("$section.analyses.store", $bioassay) }}"
                class="mb-3" id="analysisUploadForm">
                @csrf

                {{-- Datos del equipo (se abre solo si falta un dato) --}}
                <details class="border rounded bg-white mb-3" id="an_equipment">
                    <summary class="px-3 py-2 small">
                        <span class="fw-bold">Datos del equipo</span>
                        <span class="text-muted d-block" id="an_equipment_summary"></span>
                    </summary>
                    <div class="row g-2 px-3 pb-3">
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-bold mb-1" for="an_microscope">Microscopio</label>
                            <select name="microscope_id" id="an_microscope" class="form-select form-select-sm" required>
                                @foreach ($microscopes as $equipment)
                                    <option value="{{ $equipment->id }}" {{ (int) optional($prefill)->microscope_id === $equipment->id ? 'selected' : '' }}>{{ $equipment->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-bold mb-1" for="an_camera">Cámara</label>
                            <select name="camera_id" id="an_camera" class="form-select form-select-sm" required>
                                @foreach ($cameras as $equipment)
                                    <option value="{{ $equipment->id }}" {{ (int) optional($prefill)->camera_id === $equipment->id ? 'selected' : '' }}>{{ $equipment->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-bold mb-1" for="an_magnification">Aumento</label>
                            <input type="text" name="magnification" id="an_magnification" list="an_magnifications" maxlength="20"
                                value="{{ optional($prefill)->magnification }}" placeholder="ej. 10x"
                                class="form-control form-control-sm" required>
                            <datalist id="an_magnifications">
                                <option value="4x"><option value="10x"><option value="20x"><option value="40x">
                            </datalist>
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-bold mb-1" for="an_fixative">Fijador</label>
                            <select name="fixative" id="an_fixative" class="form-select form-select-sm" required>
                                <option value="">Elegir…</option>
                                @foreach ($fixatives as $value => $label)
                                    <option value="{{ $value }}" {{ optional($prefill)->fixative === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-bold mb-1" for="an_captured">Fecha de captura</label>
                            <input type="text" name="captured_at" id="an_captured" value="{{ now()->format('Y-m-d H:i') }}"
                                class="form-control form-control-sm datetimepicker">
                        </div>
                        @if ($opticals->isNotEmpty())
                            <div class="col-12">
                                <label class="form-label small fw-bold mb-1" for="an_optical">Configuración óptica</label>
                                <select name="optical_configuration_id" id="an_optical" class="form-select form-select-sm">
                                    <option value="">Sin calibración</option>
                                    @foreach ($opticals as $optical)
                                        <option value="{{ $optical->id }}" {{ (int) optional($prefill)->optical_configuration_id === $optical->id ? 'selected' : '' }}>{{ $optical->label() }}</option>
                                    @endforeach
                                </select>
                                <div class="form-check mt-1">
                                    <input class="form-check-input" type="checkbox" name="requested_um" value="1" id="an_um">
                                    <label class="form-check-label small" for="an_um">Medir en µm</label>
                                </div>
                            </div>
                        @endif
                    </div>
                </details>

                {{-- Fotos: arrastrar y soltar o elegirlas --}}
                <div class="an-dropzone border border-2 rounded bg-white p-3 mb-2 text-center" id="an_dropzone">
                    <i class="bi bi-cloud-arrow-up fs-3 text-muted d-block" aria-hidden="true"></i>
                    <label class="form-label small mb-2" for="an_image">Arrastra las fotos aquí o elígelas (JPG, PNG o BMP; máx. 20 MB cada una)</label>
                    <input type="file" name="image" id="an_image" multiple accept=".jpg,.jpeg,.png,.bmp,image/jpeg,image/png,image/bmp"
                        class="form-control form-control-sm" required>
                </div>
                <div class="small text-success mb-2 d-none" id="an_complete">
                    <i class="bi bi-check-circle me-1"></i>Réplica completa. Para cambiar una foto, reemplázala o anúlala.
                </div>
                <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-success px-4" id="an_submit">
                        <i class="bi bi-cpu me-2"></i>Analizar
                    </button>
                </div>

                {{-- Cola de envío (la llena el script del panel) --}}
                <div class="alert alert-danger py-2 small mt-3 mb-0 d-none" id="an_errors" role="alert"></div>
                <div class="mt-3 d-none" id="an_queue">
                    <div class="fw-bold small mb-1" id="an_queue_title"></div>
                    <ul class="list-group small" id="an_queue_list"></ul>
                    <div class="mt-2" id="an_queue_actions"></div>
                </div>
                <div class="alert alert-info py-2 small mt-3 mb-0 d-none" id="an_notice" role="status"></div>
            </form>
        @endif

        {{-- Fotos de la réplica --}}
        <h6 class="fw-bold mt-3">Fotos vigentes</h6>
        <div class="alert py-2 small d-none" id="an_photo_message" role="status"></div>
        <ul class="list-group mb-3" id="an_current"></ul>
        <details class="d-none" id="an_history">
            <summary class="small fw-bold mb-2">Fallidas, reemplazadas y anuladas (<span id="an_history_count">0</span>)</summary>
            <ul class="list-group" id="an_history_list"></ul>
        </details>
    </div>
</div>

@push('styles')
<style>
    /* Celdas de la planilla calculadas desde las fotos (solo lectura) */
    #bioassayForm input.ia-cell { background-color: #e7f1ff; color: #084298; font-weight: 600; }
    /* Botón de fotos de cada réplica en la planilla */
    .an-cell-btn { font-size: 0.7rem; line-height: 1.4; white-space: nowrap; }
    /* Réplica completa: verde de estado (el tema vuelve rojos .btn-success y .btn-primary, pero mantiene el verde de "completada") */
    .an-cell-btn.an-complete {
        --bs-btn-color: #fff; --bs-btn-bg: var(--bs-success); --bs-btn-border-color: var(--bs-success);
        --bs-btn-hover-color: #fff; --bs-btn-hover-bg: #146c43; --bs-btn-hover-border-color: #146c43;
        --bs-btn-active-color: #fff; --bs-btn-active-bg: #146c43; --bs-btn-active-border-color: #146c43;
    }
    /* Panel lateral: deja ver la planilla en pantallas grandes y ocupa todo el ancho en las chicas */
    #analysisOffcanvas { --bs-offcanvas-width: 520px; }
    @media (max-width: 575.98px) { #analysisOffcanvas { --bs-offcanvas-width: 100%; } }
    .an-dropzone { border-style: dashed !important; }
    .an-dropzone.an-drop-active { border-color: #0d6efd !important; background-color: #e7f1ff !important; }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const sheetLinked = @json($sheetLinked);
    const larvaLabel = @json($larvaLabel);
    const target = @json($target);
    const replicas = @json($panelConfig['replicas']);
    const rows = @json($panelConfig['rows']);              // orden de la planilla
    const rowLabels = @json($rowLabels);
    const totals = @json((object) $replicaTotals);         // "fila|réplica" → conteos de las fotos vigentes
    const photos = @json((object) $photosByReplica->toArray()); // "fila|réplica" → fotos (todos los estados)
    const stateUrl = @json(route("$section.analyses.state", $bioassay));

    const offcanvas = document.getElementById('analysisOffcanvas');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;

    const key = (row, replica) => `${row}|${replica}`;
    const photosText = (n) => n === 1 ? '1 foto' : `${n} fotos`;
    const reviewedText = (reviewed, current) => `${reviewed} de ${current} ${current === 1 ? 'foto revisada' : 'fotos revisadas'}`;
    const number = (n) => Number(n).toLocaleString('es-CL', { maximumFractionDigits: 2 });
    const replicaLabel = (row, replica) => `${rowLabels[row]} · Réplica ${replica}`;
    const replicaOf = (row, replica) => totals[key(row, replica)]
        || { row_key: row, replica: Number(replica), larva: 0, total: 0, percent: null, photos: 0, reviewed: 0, target, complete: false };

    // Crea un elemento. Los atributos aria-*, data-* y role van con setAttribute; el resto, como propiedades.
    function el(tag, attributes = {}, ...children) {
        const element = document.createElement(tag);
        Object.entries(attributes).forEach(([name, value]) => {
            if (/^(aria-|data-|role$)/.test(name)) element.setAttribute(name, value);
            else element[name] = value;
        });
        element.append(...children.filter((child) => child !== null && child !== undefined));

        return element;
    }

    function showMessages(box, messages) {
        box.replaceChildren(...messages.map((text) => el('div', { textContent: text })));
        box.classList.toggle('d-none', messages.length === 0);
    }

    // Confirmación con SweetAlert (o la del navegador si no cargó)
    function confirmDialog(title, text, button) {
        if (!window.Swal) return Promise.resolve(window.confirm(`${title}\n\n${text}`));

        return Swal.fire({
            title, text, icon: 'warning', showCancelButton: true,
            confirmButtonColor: '#D12421', cancelButtonColor: '#6c757d',
            confirmButtonText: button, cancelButtonText: 'Cancelar',
        }).then((result) => result.isConfirmed);
    }

    // ===== Celdas de la planilla =====

    function cellInputs(row, replica) {
        const prefix = row === 'control' ? 'control' : `rows[${row}]`;

        return ['larva', 'total'].map((field) => document.querySelector(`#bioassayForm input[name="${prefix}[r${replica}_${field}]"]`));
    }

    // Las réplicas con fotos vigentes muestran los conteos de la IA (o los revisados) y no se editan a mano.
    // Si una réplica pierde sus fotos vigentes, sus celdas se vacían (como en el servidor) y vuelven a ser
    // editables. notify: si un valor cambió, dispara 'input' para que la planilla recalcule % y promedios.
    function syncCells(t, notify) {
        cellInputs(t.row_key, t.replica).forEach((input, index) => {
            if (!input) return;
            const field = index === 0 ? 'larva' : 'total';
            const wasCalculated = input.classList.contains('ia-cell');
            const before = input.value;

            if (t.photos > 0) {
                input.readOnly = true;
                input.classList.add('ia-cell');
                input.title = `Calculado desde ${photosText(t.photos)} (IA o revisión del operador). Para cambiarlo, revisa, reemplaza o anula una foto.`;
                input.value = t[field];
            } else {
                input.readOnly = false;
                input.classList.remove('ia-cell');
                input.removeAttribute('title');
                if (wasCalculated) input.value = '';
            }
            if (notify && input.value !== before) input.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }

    // Valores escritos a mano en una réplica sin fotos vigentes, o null
    function manualValues(row, replica) {
        if (!sheetLinked || replicaOf(row, replica).photos > 0) return null;
        const [larva, total] = cellInputs(row, replica).map((input) => (input ? input.value : ''));

        return larva === '' && total === '' ? null : { larva, total };
    }

    // Botón con el avance de la réplica, junto a su par larva/total
    const cellButtons = {};

    function updateCellButton(row, replica) {
        const button = cellButtons[key(row, replica)];
        if (!button) return;
        const t = replicaOf(row, replica);
        // Sin fotos: gris; en curso: contorno rojo (tema); completa: verde de estado con ✓
        const style = t.photos === 0 ? 'btn-outline-secondary' : (t.complete ? 'an-complete' : 'btn-outline-primary');
        const label = `Fotos de ${rowLabels[row]}, réplica ${replica}: ${t.total} de ${target} individuos${t.complete ? ' (completa)' : ''}`;

        button.className = `btn btn-sm w-100 mt-1 py-0 px-1 d-print-none an-cell-btn ${style}`;
        button.setAttribute('aria-label', label);
        button.title = label;
        button.replaceChildren(el('i', { className: `bi ${t.complete ? 'bi-check-circle-fill' : 'bi-camera'} me-1`, 'aria-hidden': 'true' }), `${t.total}/${target}`);
    }

    if (sheetLinked) {
        rows.forEach((row) => {
            for (let replica = 1; replica <= replicas; replica++) {
                const [larvaInput] = cellInputs(row, replica);
                const pair = larvaInput && larvaInput.closest('.fraction-input');
                if (!pair) continue;

                const button = el('button', {
                    type: 'button', 'data-bs-toggle': 'offcanvas', 'data-bs-target': '#analysisOffcanvas',
                    'data-row': row, 'data-replica': replica,
                });
                pair.after(button);
                cellButtons[key(row, replica)] = button;
                updateCellButton(row, replica);
            }
        });
        Object.values(totals).forEach((t) => syncCells(t, false));
    }

    // ===== Resumen =====

    const summary = document.getElementById('an_summary');
    const summaryBody = document.getElementById('an_summary_body');
    const summaryTemplate = document.getElementById('an_summary_template');

    function updateSummary(row, replica) {
        const k = key(row, replica);
        const list = photos[k] || [];
        let tr = Array.from(summaryBody.rows).find((r) => r.dataset.key === k);

        if (!tr) {
            if (list.length === 0) return;
            tr = summaryTemplate.content.firstElementChild.cloneNode(true);
            tr.dataset.key = k;
            tr.dataset.order = rows.indexOf(row) * 10 + Number(replica);
            tr.querySelector('.js-label').textContent = replicaLabel(row, replica);
            const opener = tr.querySelector('.js-open');
            opener.dataset.row = row;
            opener.dataset.replica = replica;
            opener.setAttribute('aria-label', `Abrir las fotos de ${replicaLabel(row, replica)}`);
            const next = Array.from(summaryBody.rows).find((r) => Number(r.dataset.order) > Number(tr.dataset.order));
            summaryBody.insertBefore(tr, next || null);
            summary.classList.remove('d-none');
            document.getElementById('an_summary_empty').classList.add('d-none');
        }

        tr.querySelector('.js-current').textContent = sheetLinked
            ? replicaOf(row, replica).photos
            : list.filter((p) => p.status === 'completed').length;
        if (sheetLinked) {
            const t = replicaOf(row, replica);
            tr.querySelector('.js-counts').textContent = `${t.larva} / ${t.total}`;
            setProgress(tr.querySelector('.js-progress'), t);
            tr.querySelector('.js-progress-text').textContent = `${t.total} de ${target} individuos`;
            tr.querySelector('.js-reviewed').textContent = reviewedText(t.reviewed, t.photos);
        }
    }

    function setProgress(progress, t) {
        progress.setAttribute('aria-valuenow', t.total);
        progress.firstElementChild.style.width = `${Math.min(100, Math.round(t.total / target * 100))}%`;
        progress.firstElementChild.classList.toggle('bg-success', t.complete);
    }

    // ===== Panel lateral =====

    const form = document.getElementById('analysisUploadForm'); // no existe si no se puede subir fotos
    const errorsBox = document.getElementById('an_errors');
    const notice = document.getElementById('an_notice');
    const photoMessage = document.getElementById('an_photo_message');

    let current = null;   // réplica abierta: { row, replica }
    let running = false;  // hay una cola de fotos enviándose
    let queueRow = null;
    let queueReplica = null;

    const isCurrent = (row, replica) => current && current.row === row && current.replica === Number(replica);

    // Después de cada respuesta: conteos, celdas, botón de la celda, resumen y, si está abierta, la réplica
    function applyState(row, replica, body) {
        const k = key(row, replica);
        if (body.replica) totals[k] = body.replica;
        if (body.photos) photos[k] = body.photos;

        if (sheetLinked) {
            syncCells(replicaOf(row, replica), true);
            updateCellButton(row, replica);
        }
        updateSummary(row, replica);
        if (isCurrent(row, replica)) render();
        updateValidateWarning();
    }

    function select(row, replica) {
        if (running && (row !== queueRow || replica !== queueReplica)) {
            showMessages(errorsBox, [`Espera a que terminen de enviarse las fotos de ${replicaLabel(queueRow, queueReplica)} para cambiar de réplica.`]);
            return;
        }

        if (!isCurrent(row, replica) && form) {
            // Otra réplica: la cola y los mensajes de la anterior ya no corresponden
            showMessages(errorsBox, []);
            showMessages(notice, []);
            document.getElementById('an_queue').classList.add('d-none');
        }
        if (!isCurrent(row, replica)) showMessages(photoMessage, []);
        current = { row, replica };
        render();
        if (stale.has(key(row, replica))) refresh(current); // sus fotos pudieron cambiar en otra pestaña
    }

    // redrawPhotos: false deja la lista de fotos como está (refresh() con un formulario abierto o sin cambios)
    function render(redrawPhotos = true) {
        const { row, replica } = current;
        const t = replicaOf(row, replica);

        document.getElementById('an_title').textContent = replicaLabel(row, replica);
        if (sheetLinked) {
            setProgress(document.getElementById('an_progress'), t);
            const percent = t.percent === null ? `sin % de ${larvaLabel}` : `${number(t.percent)} % de ${larvaLabel}`;
            document.getElementById('an_progress_text').textContent =
                `${t.total} de ${target} individuos · Larva/Total: ${t.larva} / ${t.total} · ${percent} · ${reviewedText(t.reviewed, t.photos)}`;
        }

        if (form) renderUpload(t);
        if (redrawPhotos) renderPhotos();
    }

    // Abrir desde un botón (celda o resumen) con el panel cerrado: Bootstrap avisa qué botón lo abrió
    offcanvas.addEventListener('show.bs.offcanvas', (event) => {
        const opener = event.relatedTarget;
        if (opener && opener.dataset.row) select(opener.dataset.row, Number(opener.dataset.replica));
    });

    // Con el panel abierto, el botón de otra réplica cambia de réplica en vez de cerrar el panel.
    // Va en window (captura) porque Bootstrap escucha los clics en document, también en captura.
    window.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-bs-target="#analysisOffcanvas"]');
        if (!opener || !offcanvas.classList.contains('show') || isCurrent(opener.dataset.row, opener.dataset.replica)) return;

        event.preventDefault();
        event.stopPropagation();
        select(opener.dataset.row, Number(opener.dataset.replica));
    }, true);

    // ===== Fotos de la réplica =====

    async function request(url, data) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            });

            return { response, body: await response.json().catch(() => null) };
        } catch (error) {
            return { response: null, body: null };
        }
    }

    function failureText(response, body) {
        if (!response) return 'No hubo respuesta del servidor.';
        if (response.status === 422 && body && body.errors) return Object.values(body.errors).flat().join(' ');
        const reasons = { 403: 'Sin permiso para modificar este bioensayo.', 419: 'La sesión expiró; recarga la página.' };

        return reasons[response.status] || `Error del servidor (HTTP ${response.status}).`;
    }

    // Formulario de reemplazar o anular abierto (o enviándose) en la lista de fotos
    const actionOpen = () => offcanvas.querySelector('.an-action') !== null;
    let photosOutdated = false; // refresh() trajo fotos nuevas pero no redibujó la lista por un formulario abierto

    function renderPhotos() {
        photosOutdated = false;
        const list = photos[key(current.row, current.replica)] || [];
        const valid = list.filter((p) => p.status === 'completed');
        const others = list.filter((p) => p.status !== 'completed');

        document.getElementById('an_current').replaceChildren(...(valid.length
            ? valid.map(photoItem)
            : [el('li', { className: 'list-group-item small text-muted', textContent: 'Esta réplica no tiene fotos vigentes.' })]));
        document.getElementById('an_history_count').textContent = others.length;
        document.getElementById('an_history_list').replaceChildren(...others.map(photoItem));
        document.getElementById('an_history').classList.toggle('d-none', others.length === 0);
    }

    // «Sin revisar», «Revisada sin cambios» o «Revisada · N cambios» (solo fotos vigentes)
    function reviewBadge(p) {
        if (p.status !== 'completed') return null;
        if (!p.review) return el('span', { className: 'badge bg-light text-dark border', textContent: 'Sin revisar' });
        const changes = p.review.changes;
        const text = changes === 0 ? 'Revisada sin cambios' : `Revisada · ${changes} ${changes === 1 ? 'cambio' : 'cambios'}`;

        return el('span', { className: 'badge bg-info text-dark', textContent: text });
    }

    function photoItem(p) {
        const countText = (larva, total) => larva !== null ? `Larva/Total: ${larva} / ${total}` : `${total} instancias`;
        const differs = p.ai && p.total !== null && (p.larva !== p.ai.larva || p.total !== p.ai.total);
        const counts = p.total === null ? null
            : el('div', {}, `${countText(p.larva, p.total)} · ${p.border} en el borde`,
                differs ? el('span', { className: 'text-muted ms-1', textContent: `(IA: ${p.ai.larva !== null ? `${p.ai.larva} / ` : ''}${p.ai.total})` }) : null);

        const info = el('div', {},
            el('div', {}, el('strong', { textContent: `Foto ${p.photo_number}` }), ' ',
                el('span', { className: `badge bg-${p.status_color}`, textContent: p.status_text }), ' ', reviewBadge(p)),
            counts,
            p.status === 'failed' ? el('div', { className: 'text-danger', textContent: `${p.error_message} (${p.error_code})` }) : null,
            p.voided_text ? el('div', { textContent: `${p.voided_text} · Motivo: ${p.reason}` }) : null,
            p.replaced_by ? el('div', { textContent: `→ reemplazada por la foto ${p.replaced_by}` }) : null,
            el('div', { className: 'text-muted', textContent: `${p.equipment} · ${p.fixative} · ${p.analyst || '—'}, ${p.analyzed_at}` }),
        );

        const li = el('li', { className: 'list-group-item small' });
        // «Revisar» si se puede revisar la foto; si no, «Ver». La revisión se hace en el detalle, en otra pestaña.
        const review = !!p.review_url;
        const actions = el('div', { className: 'd-flex flex-wrap gap-1 justify-content-end align-items-start' },
            el('a', {
                href: p.url, target: '_blank', rel: 'noopener', className: `btn btn-sm ${review ? 'btn-outline-success' : 'btn-outline-primary'}`,
                'aria-label': `${review ? 'Revisar' : 'Ver'} la foto ${p.photo_number} (pestaña nueva)`,
            }, el('i', { className: `bi ${review ? 'bi-check2-square' : 'bi-eye'} me-1`, 'aria-hidden': 'true' }), review ? 'Revisar' : 'Ver'));

        if (p.supersede_url && form) actions.append(actionButton(li, p, 'replace'));
        if (p.void_url) actions.append(actionButton(li, p, 'void'));

        li.append(el('div', { className: 'd-flex justify-content-between gap-2' }, info, actions));

        return li;
    }

    // Reemplazar o anular: abre (o cierra) su formulario debajo de la foto
    function actionButton(li, p, kind) {
        const button = el('button', {
            type: 'button', disabled: running,
            className: kind === 'replace' ? 'btn btn-sm btn-outline-secondary' : 'btn btn-sm btn-outline-danger',
            textContent: kind === 'replace' ? 'Reemplazar' : 'Anular',
        });
        button.addEventListener('click', () => {
            const open = li.querySelector('.an-action');
            if (open) open.remove();
            if (!open || open.dataset.kind !== kind) li.append(actionForm(p, kind));
            else if (photosOutdated && !actionOpen()) renderPhotos(); // al cerrarlo se muestran las fotos al día
        });

        return button;
    }

    function actionForm(p, kind) {
        const replace = kind === 'replace';
        const file = replace ? el('input', {
            type: 'file', required: true, accept: document.getElementById('an_image').accept,
            className: 'form-control form-control-sm mb-2', 'aria-label': `Foto que reemplaza a la foto ${p.photo_number}`,
        }) : null;
        const reason = el('input', {
            type: 'text', required: true, minLength: 5, maxLength: 1000,
            className: 'form-control form-control-sm mb-2', placeholder: 'Motivo (obligatorio)', 'aria-label': 'Motivo',
        });
        const error = el('div', { className: 'text-danger small mb-2 d-none', role: 'alert' });
        const submit = el('button', {
            type: 'submit', className: replace ? 'btn btn-sm btn-warning w-100' : 'btn btn-sm btn-danger w-100',
            textContent: replace ? 'Analizar y reemplazar' : 'Anular foto',
        });
        const actionFormEl = el('form', { className: 'an-action mt-2 p-2 border rounded bg-light', 'data-kind': kind }, file, reason, error, submit);

        actionFormEl.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (running) return;
            if (!replace && !(await confirmDialog('¿Anular esta foto?', 'Dejará de contar para la réplica. No se borra: queda registrada con su motivo.', 'Sí, anular'))) return;

            // Reemplazar usa los datos del equipo del panel; anular solo envía el motivo
            const data = replace ? new FormData(form) : new FormData();
            if (replace) data.set('image', file.files[0], file.files[0].name);
            else data.set('_method', 'PATCH');
            data.set('reason', reason.value);

            submit.disabled = true;
            submit.textContent = replace ? 'Analizando…' : 'Anulando…';
            const { response, body } = await request(replace ? p.supersede_url : p.void_url, data);

            // Ya reemplazada o anulada (otra pestaña u otra persona): se avisa a la vista y se muestra dónde quedó
            if (response && response.status === 409 && body) {
                applyState(p.row_key, p.replica, body);
                showPhotoMessage('warning', [body.message]);
                document.getElementById('an_history').open = true;
                photoMessage.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                return;
            }
            if (!response || !response.ok || !body || !body.analysis) {
                showMessages(error, [failureText(response, body)]);
                submit.disabled = false;
                submit.textContent = replace ? 'Analizar y reemplazar' : 'Anular foto';
                return;
            }

            applyState(p.row_key, p.replica, body);
            const failed = replace && body.status !== 'completed';
            showPhotoMessage(failed ? 'danger' : 'success', [body.message].concat(body.warning ? [body.warning] : []));
        });

        return actionFormEl;
    }

    function showPhotoMessage(color, messages) {
        photoMessage.className = `alert alert-${color} py-2 small`;
        showMessages(photoMessage, messages);
    }

    // ===== Al volver a la pestaña =====
    // Lo revisado en otra pestaña (el detalle de una foto) se ve sin recargar: se piden los totales de todas
    // las réplicas y las fotos de la réplica abierta, y se actualizan las celdas, sus botones, el resumen y
    // el panel. Como máximo una vez cada 2 s y nunca durante una cola de envío. Las fotos de las demás
    // réplicas quedan marcadas para pedirlas al abrirlas. La lista de fotos de la réplica abierta solo se
    // redibuja si sus datos cambiaron y no hay un formulario de reemplazar o anular abierto (al volver del
    // selector de archivos la ventana recupera el foco); si lo hay, se redibuja al cerrarlo o enviarlo.

    const stale = new Set();
    let lastRefresh = 0;

    // target: réplica cuyas fotos se piden ahora (al abrirla); sin target, la abierta si el panel se ve
    async function refresh(target) {
        if (running) return;
        if (!target && Date.now() - lastRefresh < 2000) return;
        lastRefresh = Date.now();

        const open = target || (current && offcanvas.classList.contains('show') ? current : null);
        const url = open ? `${stateUrl}?${new URLSearchParams({ row_key: open.row, replica: open.replica })}` : stateUrl;
        let body = null;
        try {
            const response = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            if (response.ok) body = await response.json();
        } catch (error) {
            return;
        }
        if (!body || running) return;

        const keys = new Set(Object.keys(totals).concat(Object.keys(body.replicas)));
        Object.keys(totals).forEach((k) => delete totals[k]);
        Object.assign(totals, body.replicas);
        Object.keys(photos).forEach((k) => stale.add(k));
        const photosChanged = open !== null && JSON.stringify(photos[key(open.row, open.replica)] || []) !== JSON.stringify(body.photos);
        if (open) {
            photos[key(open.row, open.replica)] = body.photos;
            stale.delete(key(open.row, open.replica));
        }

        keys.forEach((k) => {
            const [row, replica] = k.split('|');
            if (sheetLinked) {
                syncCells(replicaOf(row, replica), true);
                updateCellButton(row, Number(replica));
            }
            updateSummary(row, Number(replica));
        });
        if (open && isCurrent(open.row, open.replica)) {
            if (photosChanged && actionOpen()) photosOutdated = true;
            render(photosChanged && !actionOpen());
        }
        updateValidateWarning();
    }

    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refresh(null); });
    window.addEventListener('focus', () => refresh(null));

    // ===== Aviso al validar =====
    // Si hay fotos vigentes sin revisar, el diálogo de validación (data-confirm-text, lo lee el layout) lo
    // dice. Revisar es opcional: no se bloquea.

    const validateForm = document.getElementById('validateBioassayForm');
    const validateText = validateForm ? (validateForm.dataset.confirmText || '') : '';

    function updateValidateWarning() {
        if (!validateForm) return;
        const unreviewed = sheetLinked
            ? Object.values(totals).reduce((sum, t) => sum + t.photos - t.reviewed, 0)
            : Object.values(photos).flat().filter((p) => p.status === 'completed' && !p.review).length;
        const warning = unreviewed === 0 ? ''
            : `\nHay ${unreviewed} ${unreviewed === 1 ? 'foto' : 'fotos'} sin revisar. Puedes validar igual o revisarlas antes.`;
        validateForm.dataset.confirmText = validateText + warning;
    }

    updateValidateWarning();

    // ===== Subida de varias fotos =====

    if (!form) return;

    const fileInput = document.getElementById('an_image');
    const submit = document.getElementById('an_submit');
    const dropzone = document.getElementById('an_dropzone');
    const equipment = document.getElementById('an_equipment');
    const queueBox = document.getElementById('an_queue');
    const queueTitle = document.getElementById('an_queue_title');
    const queueList = document.getElementById('an_queue_list');
    const queueActions = document.getElementById('an_queue_actions');
    const manualBox = document.getElementById('an_manual');

    let queue = [];
    let warning = null;    // última advertencia del servidor (calibración)

    const equipmentFields = ['an_microscope', 'an_camera', 'an_magnification', 'an_fixative'].map((id) => document.getElementById(id));
    const optionText = (select) => (select.selectedOptions[0] ? select.selectedOptions[0].textContent : '—');

    function showEquipment() {
        const [microscope, camera, magnification, fixative] = equipmentFields;
        document.getElementById('an_equipment_summary').textContent =
            `${optionText(microscope)} / ${optionText(camera)} · ${magnification.value || 'sin aumento'} · ${fixative.value ? optionText(fixative) : 'sin fijador'}`;
    }

    function renderUpload(t) {
        const manual = manualValues(current.row, current.replica);
        manualBox.textContent = manual
            ? `Esta réplica tiene valores ingresados a mano (larva ${manual.larva || '—'}, total ${manual.total || '—'}). Al analizar la primera foto se reemplazarán por los conteos de la IA.`
            : '';
        manualBox.classList.toggle('d-none', !manual);

        document.getElementById('an_complete').classList.toggle('d-none', !(sheetLinked && t.complete));
        submit.disabled = running || (sheetLinked && t.complete);
        if (equipmentFields.some((field) => field.value.trim() === '')) equipment.open = true;
        showEquipment();
    }

    function setBusy(busy) {
        running = busy;
        fileInput.disabled = busy;
        render();
    }

    const STATE_CLASSES = { pending: 'text-muted', running: 'text-primary', done: 'text-success', failed: 'text-danger', skipped: 'text-secondary' };

    function setState(item, state, text, url) {
        item.state = state;
        item.stateEl.className = STATE_CLASSES[state];
        item.stateEl.textContent = text;
        if (url) item.stateEl.append(el('a', { href: url, target: '_blank', rel: 'noopener', textContent: 'Ver', className: 'ms-2' }));
    }

    function newItem(file) {
        const stateEl = el('span');
        const li = el('li', { className: 'list-group-item d-flex justify-content-between gap-2' },
            el('span', { className: 'text-break', textContent: file.name }), stateEl);
        const item = { file, li, stateEl, state: null };
        setState(item, 'pending', 'En cola');

        return item;
    }

    const pending = () => queue.filter((item) => item.state === 'pending');

    // reason: 'complete' (réplica completa) o 'file' (foto repetida o archivo no válido)
    function skip(item, reason, text) {
        item.skipReason = reason;
        setState(item, 'skipped', `No enviada: ${text}`);
    }

    function skipPending() {
        pending().forEach((item) => skip(item, 'complete', 'réplica completa'));
    }

    // Envía una foto. Devuelve false si hay que detener la cola.
    async function send(item) {
        setState(item, 'running', 'Analizando…');

        const data = new FormData(form);
        data.set('row_key', queueRow);
        data.set('replica', queueReplica);
        data.set('image', item.file, item.file.name);

        const { response, body } = await request(form.action, data);
        if (!response) {
            setState(item, 'failed', 'Falló: no hubo respuesta del servidor.');
            return false;
        }

        if (response.status === 422) {
            const errors = (body && body.errors) || {};
            const fields = Object.keys(errors);

            // Error solo de este archivo (repetida, formato, tamaño): se salta y la cola sigue
            if (fields.length === 1 && fields[0] === 'image') {
                skip(item, 'file', errors.image.join(' '));
                return true;
            }

            showMessages(errorsBox, Object.values(errors).flat().concat(fields.length ? [] : [(body && body.message) || 'Datos no válidos.']));
            if (errors.replica) {
                skip(item, 'complete', 'réplica completa');
                skipPending();
            } else {
                equipment.open = true;
                setState(item, 'pending', 'En cola (revisa los datos del equipo)');
            }
            return false;
        }

        if (!response.ok || !body || !body.analysis) {
            setState(item, 'failed', `Falló: ${failureText(response, body)}`);
            return false;
        }

        applyState(queueRow, queueReplica, body);
        if (body.warning) {
            warning = body.warning;
            showMessages(notice, [warning]);
        }

        const analysis = body.analysis;
        if (analysis.status !== 'completed') {
            setState(item, 'failed', `Falló: ${analysis.error_message} (${analysis.error_code}). Quedó registrada.`, analysis.url);
            return false;
        }

        const counts = analysis.larva !== null ? `${analysis.larva} / ${analysis.total}` : `${analysis.total} instancias`;
        setState(item, 'done', `Analizada: ${counts}`, analysis.url);

        return true;
    }

    async function run() {
        setBusy(true);
        queueActions.replaceChildren();

        for (const item of pending()) {
            if (sheetLinked && replicaOf(queueRow, queueReplica).complete) {
                skipPending();
                break;
            }
            if (!(await send(item))) break;
        }

        setBusy(false);

        if (pending().length > 0) {
            const resume = el('button', { type: 'button', className: 'btn btn-sm btn-outline-primary', textContent: 'Continuar con las pendientes' });
            resume.addEventListener('click', () => { showMessages(errorsBox, []); run(); });
            queueActions.append(resume);
        } else {
            showMessages(notice, (warning ? [warning] : []).concat(queueSummary()));
        }
    }

    // "Analizadas: X. No enviadas: Y (réplica completa: a; foto repetida o archivo no válido: b). Fallidas: z." sin las partes en cero
    function queueSummary() {
        const count = (test) => queue.filter(test).length;
        const done = count((item) => item.state === 'done');
        const failedCount = count((item) => item.state === 'failed');
        const complete = count((item) => item.state === 'skipped' && item.skipReason === 'complete');
        const invalid = count((item) => item.state === 'skipped' && item.skipReason === 'file');

        const reasons = [];
        if (complete) reasons.push(`réplica completa: ${complete}`);
        if (invalid) reasons.push(`foto repetida o archivo no válido: ${invalid}`);

        const parts = [];
        if (done) parts.push(`Analizadas: ${done}.`);
        if (complete + invalid) parts.push(`No enviadas: ${complete + invalid} (${reasons.join('; ')}).`);
        if (failedCount) parts.push(`Fallidas: ${failedCount}.`);

        return parts.join(' ');
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (running || !current || fileInput.files.length === 0) return;

        const manual = manualValues(current.row, current.replica);
        if (manual && !(await confirmDialog(
            '¿Reemplazar los valores ingresados a mano?',
            `La réplica tiene larva ${manual.larva || '—'} y total ${manual.total || '—'} escritos a mano. Al analizar la primera foto se reemplazarán por los conteos de la IA.`,
            'Sí, analizar'
        ))) return;

        queueRow = current.row;
        queueReplica = current.replica;
        queue = Array.from(fileInput.files).map(newItem);
        warning = null;
        fileInput.value = '';

        showMessages(errorsBox, []);
        showMessages(notice, []);
        queueList.replaceChildren(...queue.map((item) => item.li));
        queueTitle.textContent = `Envío de ${photosText(queue.length)}`;
        queueBox.classList.remove('d-none');
        run();
    });

    // Un dato del equipo sin completar abre su bloque, para que el navegador pueda señalarlo
    form.addEventListener('invalid', () => { equipment.open = true; }, true);
    equipmentFields.forEach((field) => field.addEventListener('change', showEquipment));

    // Arrastrar y soltar las fotos sobre la zona de subida
    ['dragenter', 'dragover'].forEach((type) => dropzone.addEventListener(type, (event) => {
        event.preventDefault();
        if (!running) dropzone.classList.add('an-drop-active');
    }));
    ['dragleave', 'drop'].forEach((type) => dropzone.addEventListener(type, () => dropzone.classList.remove('an-drop-active')));
    dropzone.addEventListener('drop', (event) => {
        event.preventDefault();
        if (!running && event.dataTransfer.files.length > 0) fileInput.files = event.dataTransfer.files;
    });
});
</script>
@endpush
