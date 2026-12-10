{{--
    Pestaña Calibraciones: el historial de cada configuración óptica, de la más reciente a la más antigua.
    Una calibración que ya usó un análisis no se edita; para cambiar el valor se registra una nueva.
--}}
@forelse ($configurations as $configuration)
    @php $currentId = optional($configuration->calibrationValidAt(today()))->id; @endphp
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <span class="fw-bold">{{ $configuration->label() }}</span>
                <span class="text-muted small">· {{ $configuration->microscope->label() }} · {{ $configuration->camera->label() }}</span>
                @if ($configuration->status !== 'active')
                    <span class="badge bg-secondary ms-1">{{ \App\Models\OpticalConfiguration::STATUSES[$configuration->status] ?? $configuration->status }}</span>
                @endif
            </div>
            <a href="{{ route('equipment.calibration-create', $configuration) }}" class="btn btn-sm btn-danger">
                <i class="bi bi-plus-lg me-1"></i> Registrar calibración
            </a>
        </div>
        <div class="card-body table-responsive">
            @if ($configuration->calibrations->isEmpty())
                <p class="text-muted mb-0">Sin calibraciones registradas.</p>
            @else
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Calibrada el</th>
                            <th>Vigente hasta</th>
                            <th class="text-end">µm/px</th>
                            <th>Micrómetro de referencia</th>
                            <th>Hecha por</th>
                            <th>Notas</th>
                            <th>Usada en análisis</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($configuration->calibrations as $calibration)
                            <tr>
                                <td>
                                    {{ $calibration->calibrated_at->format('d-m-Y') }}
                                    @if ($calibration->id === $currentId)
                                        <span class="badge bg-success ms-1">Vigente</span>
                                    @endif
                                </td>
                                <td>{{ $calibration->valid_until->format('d-m-Y') }}</td>
                                <td class="text-end">{{ \App\Support\NumberFormat::format($calibration->um_per_px, 6) }}</td>
                                <td>{{ optional($calibration->referenceEquipment)->label() ?? '—' }}</td>
                                <td>{{ optional($calibration->performer)->name ?? '—' }}</td>
                                <td class="small">{{ $calibration->notes ?: '—' }}</td>
                                <td>
                                    @if ($calibration->analyses_count > 0)
                                        <span class="badge bg-info text-dark">Sí ({{ $calibration->analyses_count }})</span>
                                    @else
                                        <span class="text-muted">No</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if ($calibration->analyses_count > 0)
                                        <span class="small text-muted" title="Ya la usó un análisis: para cambiar el valor, registra una nueva">
                                            <i class="bi bi-lock"></i> No editable
                                        </span>
                                    @else
                                        <a href="{{ route('equipment.calibration-edit', $calibration) }}" class="btn btn-sm btn-light border">
                                            <i class="bi bi-pencil"></i> Corregir
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@empty
    <div class="card shadow-sm border-0">
        <div class="card-body text-center text-muted py-4">
            Primero registra una configuración óptica en la pestaña «Configuraciones ópticas».
        </div>
    </div>
@endforelse
