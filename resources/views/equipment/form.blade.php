{{--
    Crear o editar un equipo. Con $locked (ya lo usó un análisis, una configuración o una calibración) el
    código y el tipo se muestran sin poder cambiarse y el formulario no los envía.
--}}
@extends('layouts.app')

@section('content')
    @php $editing = $equipment->exists; @endphp
    <div class="container" style="max-width: 720px;">
        <h1 class="text-secondary mb-4" style="font-weight: 500;">
            <i class="bi {{ $editing ? 'bi-pencil' : 'bi-plus-lg' }} me-2"></i>{{ $editing ? 'Editar equipo' : 'Nuevo equipo' }}
        </h1>

        <div class="card shadow-sm border-0">
            <div class="card-body">
                <form action="{{ $editing ? route('equipment.update', $equipment) : route('equipment.store') }}" method="POST"
                    data-confirm="{{ $editing ? '¿Guardar los cambios?' : '¿Registrar el equipo?' }}" data-confirm-icon="question"
                    data-confirm-color="#198754" data-confirm-button="{{ $editing ? 'Sí, guardar' : 'Sí, registrar' }}">
                    @csrf
                    @if ($editing)
                        @method('PUT')
                    @endif

                    @if ($locked)
                        <div class="alert alert-info small py-2">
                            <i class="bi bi-lock me-1"></i>Este equipo ya se usó: su código y su tipo no se pueden cambiar.
                            Si cambió el equipo, dalo de baja y registra uno nuevo.
                        </div>
                    @endif

                    <div class="row g-3 mb-3">
                        <div class="col-md-5">
                            <label for="code" class="form-label">Código</label>
                            <input type="text" id="code" name="code" maxlength="50" placeholder="ej. EQ-MIC-01"
                                class="form-control @error('code') is-invalid @enderror"
                                value="{{ old('code', $equipment->code) }}" {{ $locked ? 'disabled' : 'required' }}>
                            @error('code') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-7">
                            <label for="type" class="form-label">Tipo</label>
                            <select id="type" name="type" class="form-select @error('type') is-invalid @enderror" {{ $locked ? 'disabled' : 'required' }}>
                                <option value="">Selecciona un tipo</option>
                                @foreach (\App\Models\Equipment::TYPES as $value => $label)
                                    <option value="{{ $value }}" {{ old('type', $equipment->type) === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('type') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="name" class="form-label">Nombre</label>
                        <input type="text" id="name" name="name" maxlength="255" placeholder="ej. Microscopio triocular"
                            class="form-control @error('name') is-invalid @enderror"
                            value="{{ old('name', $equipment->name) }}" required>
                        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="row g-3 mb-3">
                        @foreach (['brand' => 'Marca', 'model' => 'Modelo', 'serial_number' => 'N.º de serie', 'location' => 'Ubicación'] as $field => $label)
                            <div class="col-md-6">
                                <label for="{{ $field }}" class="form-label">{{ $label }} <span class="text-muted small">(opcional)</span></label>
                                <input type="text" id="{{ $field }}" name="{{ $field }}" maxlength="255"
                                    class="form-control @error($field) is-invalid @enderror"
                                    value="{{ old($field, $equipment->{$field}) }}">
                                @error($field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        @endforeach
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label">Notas <span class="text-muted small">(opcional)</span></label>
                        <textarea id="notes" name="notes" rows="3" maxlength="2000"
                            class="form-control @error('notes') is-invalid @enderror">{{ old('notes', $equipment->notes) }}</textarea>
                        @error('notes') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="d-flex flex-wrap gap-2 justify-content-end">
                        <a href="{{ route('equipment.index') }}" class="btn btn-light border">Cancelar</a>
                        <button type="submit" class="btn btn-danger">{{ $editing ? 'Guardar cambios' : 'Registrar equipo' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
