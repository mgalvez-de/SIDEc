{{-- Pestaña Configuraciones ópticas: cada una con su calibración vigente hoy (OpticalConfiguration::calibrationValidAt) --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <p class="text-muted small mb-0">Microscopio + cámara + aumento: es lo que se calibra en µm por píxel.</p>
    <a href="{{ route('equipment.configuration-create') }}" class="btn btn-danger">
        <i class="bi bi-plus-lg me-1"></i> Nueva configuración
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Código</th>
                    <th>Microscopio</th>
                    <th>Cámara</th>
                    <th>Aumento</th>
                    <th>Adaptador</th>
                    <th>Estado</th>
                    <th>Calibración vigente hoy</th>
                    <th class="text-end">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($configurations as $configuration)
                    @php $current = $configuration->calibrationValidAt(today()); @endphp
                    <tr class="{{ $configuration->status === 'active' ? '' : 'text-muted' }}">
                        <td class="fw-bold">{{ $configuration->code }}</td>
                        @foreach ([$configuration->microscope, $configuration->camera] as $part)
                            <td>
                                {{ $part->label() }}
                                @if ($part->status !== 'active')
                                    <span class="badge bg-secondary ms-1">{{ \App\Models\Equipment::STATUSES['out_of_service'] }}</span>
                                @endif
                            </td>
                        @endforeach
                        <td>{{ $configuration->objective_magnification }}</td>
                        <td>{{ $configuration->adapter ?: '—' }}</td>
                        <td>
                            <span class="badge {{ $configuration->status === 'active' ? 'bg-success' : 'bg-secondary' }}">
                                {{ \App\Models\OpticalConfiguration::STATUSES[$configuration->status] ?? $configuration->status }}
                            </span>
                        </td>
                        <td>
                            @if ($current)
                                {{ \App\Support\NumberFormat::format($current->um_per_px, 6) }} µm/px
                                <span class="d-block small text-muted">vence el {{ $current->valid_until->format('d-m-Y') }}</span>
                            @else
                                <span class="text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>Sin calibración vigente</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="d-flex justify-content-end flex-wrap gap-1">
                                <a href="{{ route('equipment.calibration-create', $configuration) }}" class="btn btn-sm btn-light border">
                                    <i class="bi bi-rulers"></i> Calibrar
                                </a>
                                <a href="{{ route('equipment.configuration-edit', $configuration) }}" class="btn btn-sm btn-light border">
                                    <i class="bi bi-pencil"></i> Editar
                                </a>
                                <form action="{{ route('equipment.configuration-toggle-status', $configuration) }}" method="POST"
                                    @if ($configuration->status === 'active')
                                        data-confirm="¿Retirar {{ $configuration->code }}?"
                                        data-confirm-text="No se podrá elegir al subir fotos. Los análisis y las calibraciones se conservan."
                                        data-confirm-button="Sí, retirar"
                                    @else
                                        data-confirm="¿Reactivar {{ $configuration->code }}?"
                                        data-confirm-icon="question" data-confirm-color="#198754"
                                        data-confirm-button="Sí, reactivar"
                                    @endif
                                    >
                                    @csrf
                                    @method('PATCH')
                                    @if ($configuration->status === 'active')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="bi bi-slash-circle"></i> Retirar
                                        </button>
                                    @else
                                        <button type="submit" class="btn btn-sm btn-outline-success">
                                            <i class="bi bi-check-circle"></i> Reactivar
                                        </button>
                                    @endif
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">No hay configuraciones ópticas registradas.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
