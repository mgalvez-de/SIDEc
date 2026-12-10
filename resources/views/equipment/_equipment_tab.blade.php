{{-- Pestaña Equipos: filtro por tipo y estado, y el listado con cuántos análisis usaron cada equipo --}}
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <form method="GET" action="{{ route('equipment.index') }}" class="d-flex flex-wrap align-items-end gap-2">
        <input type="hidden" name="pestana" value="equipos">
        <div>
            <label for="filtro_tipo" class="form-label small mb-1">Tipo</label>
            <select id="filtro_tipo" name="tipo" class="form-select form-select-sm">
                <option value="">Todos</option>
                @foreach (\App\Models\Equipment::TYPES as $value => $label)
                    <option value="{{ $value }}" {{ $type === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro_estado" class="form-label small mb-1">Estado</label>
            <select id="filtro_estado" name="estado" class="form-select form-select-sm">
                <option value="">Todos</option>
                @foreach (\App\Models\Equipment::STATUSES as $value => $label)
                    <option value="{{ $value }}" {{ $status === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="btn btn-sm btn-light border"><i class="bi bi-funnel me-1"></i>Filtrar</button>
        @if ($type || $status)
            <a href="{{ route('equipment.index') }}" class="btn btn-sm btn-link">Quitar filtro</a>
        @endif
    </form>
    <a href="{{ route('equipment.create') }}" class="btn btn-danger">
        <i class="bi bi-plus-lg me-1"></i> Nuevo equipo
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Código</th>
                    <th>Nombre</th>
                    <th>Tipo</th>
                    <th>Marca y modelo</th>
                    <th>Serie</th>
                    <th>Ubicación</th>
                    <th>Estado</th>
                    <th class="text-end">Análisis</th>
                    <th class="text-end">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($equipment as $item)
                    <tr class="{{ $item->status === 'active' ? '' : 'text-muted' }}">
                        <td class="fw-bold">{{ $item->code }}</td>
                        <td>{{ $item->name }}</td>
                        <td>{{ \App\Models\Equipment::TYPES[$item->type] ?? $item->type }}</td>
                        <td>{{ trim("{$item->brand} {$item->model}") ?: '—' }}</td>
                        <td>{{ $item->serial_number ?: '—' }}</td>
                        <td>{{ $item->location ?: '—' }}</td>
                        <td>
                            @if ($item->status === 'active')
                                <span class="badge bg-success">{{ \App\Models\Equipment::STATUSES['active'] }}</span>
                            @else
                                <span class="badge bg-secondary">{{ \App\Models\Equipment::STATUSES['out_of_service'] }}</span>
                            @endif
                        </td>
                        <td class="text-end">{{ $item->analysesCount() }}</td>
                        <td class="text-end">
                            <div class="d-flex justify-content-end gap-1">
                                <a href="{{ route('equipment.edit', $item) }}" class="btn btn-sm btn-light border">
                                    <i class="bi bi-pencil"></i> Editar
                                </a>
                                <form action="{{ route('equipment.toggle-status', $item) }}" method="POST"
                                    @if ($item->status === 'active')
                                        data-confirm="¿Dar de baja {{ $item->code }}?"
                                        data-confirm-text="Quedará fuera de servicio y no se podrá elegir al subir fotos. Los análisis hechos con él se conservan."
                                        data-confirm-button="Sí, dar de baja"
                                    @else
                                        data-confirm="¿Volver a poner en servicio {{ $item->code }}?"
                                        data-confirm-icon="question" data-confirm-color="#198754"
                                        data-confirm-button="Sí, poner en servicio"
                                    @endif
                                    >
                                    @csrf
                                    @method('PATCH')
                                    @if ($item->status === 'active')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="bi bi-slash-circle"></i> Dar de baja
                                        </button>
                                    @else
                                        <button type="submit" class="btn btn-sm btn-outline-success">
                                            <i class="bi bi-check-circle"></i> Poner en servicio
                                        </button>
                                    @endif
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="text-center text-muted py-4">No hay equipos{{ $type || $status ? ' con ese filtro' : ' registrados' }}.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
