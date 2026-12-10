{{--
    Crear o editar una configuración óptica. Solo se ofrecen microscopios y cámaras operativos. Con $locked
    (ya la usó un análisis o tiene calibraciones) el código, el microscopio, la cámara y el aumento se
    muestran sin poder cambiarse y el formulario no los envía.
--}}
@extends('layouts.app')

@section('content')
    @php $editing = $configuration->exists; @endphp
    <div class="container" style="max-width: 720px;">
        <h1 class="text-secondary mb-4" style="font-weight: 500;">
            <i class="bi {{ $editing ? 'bi-pencil' : 'bi-plus-lg' }} me-2"></i>{{ $editing ? 'Editar configuración óptica' : 'Nueva configuración óptica' }}
        </h1>

        <div class="card shadow-sm border-0">
            <div class="card-body">
                <form action="{{ $editing ? route('equipment.configuration-update', $configuration) : route('equipment.configuration-store') }}" method="POST"
                    data-confirm="{{ $editing ? '¿Guardar los cambios?' : '¿Registrar la configuración óptica?' }}" data-confirm-icon="question"
                    data-confirm-color="#198754" data-confirm-button="{{ $editing ? 'Sí, guardar' : 'Sí, registrar' }}">
                    @csrf
                    @if ($editing)
                        @method('PUT')
                    @endif

                    @if ($locked)
                        <div class="alert alert-info small py-2">
                            <i class="bi bi-lock me-1"></i>Esta configuración ya se usó o tiene calibraciones: su código, microscopio,
                            cámara y aumento no se pueden cambiar. Si cambió alguno, retírala y registra una nueva.
                        </div>
                    @elseif ($microscopes->isEmpty() || $cameras->isEmpty())
                        <div class="alert alert-warning small py-2">
                            <i class="bi bi-exclamation-triangle me-1"></i>Primero registra al menos un microscopio y una cámara operativos
                            en la pestaña <a href="{{ route('equipment.index') }}">Equipos</a>.
                        </div>
                    @endif

                    <div class="row g-3 mb-3">
                        <div class="col-md-7">
                            <label for="code" class="form-label">Código</label>
                            <input type="text" id="code" name="code" maxlength="50" placeholder="ej. OPT-MIC01-10X-CAM01"
                                class="form-control @error('code') is-invalid @enderror"
                                value="{{ old('code', $configuration->code) }}" {{ $locked ? 'disabled' : 'required' }}>
                            @error('code') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-5">
                            <label for="objective_magnification" class="form-label">Aumento del objetivo</label>
                            <input type="text" id="objective_magnification" name="objective_magnification" maxlength="20"
                                list="magnifications" placeholder="ej. 10x"
                                class="form-control @error('objective_magnification') is-invalid @enderror"
                                value="{{ old('objective_magnification', $configuration->objective_magnification) }}" {{ $locked ? 'disabled' : 'required' }}>
                            <datalist id="magnifications">
                                <option value="4x"><option value="10x"><option value="20x"><option value="40x">
                            </datalist>
                            @error('objective_magnification') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        @foreach (['microscope_id' => ['Microscopio', $microscopes, $configuration->microscope],
                                   'camera_id' => ['Cámara', $cameras, $configuration->camera]] as $field => [$label, $options, $current])
                            <div class="col-md-6">
                                <label for="{{ $field }}" class="form-label">{{ $label }}</label>
                                @if ($locked)
                                    <input type="text" id="{{ $field }}" class="form-control" value="{{ $current->label() }}" disabled>
                                @else
                                    <select id="{{ $field }}" name="{{ $field }}" class="form-select @error($field) is-invalid @enderror" required>
                                        <option value="">Selecciona</option>
                                        @foreach ($options as $equipment)
                                            <option value="{{ $equipment->id }}" {{ (int) old($field, $configuration->{$field}) === $equipment->id ? 'selected' : '' }}>
                                                {{ $equipment->label() }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error($field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="mb-3">
                        <label for="adapter" class="form-label">Adaptador <span class="text-muted small">(opcional)</span></label>
                        <input type="text" id="adapter" name="adapter" maxlength="255" placeholder="ej. C-mount 0,5x"
                            class="form-control @error('adapter') is-invalid @enderror"
                            value="{{ old('adapter', $configuration->adapter) }}">
                        @error('adapter') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label">Notas <span class="text-muted small">(opcional)</span></label>
                        <textarea id="notes" name="notes" rows="3" maxlength="2000"
                            class="form-control @error('notes') is-invalid @enderror">{{ old('notes', $configuration->notes) }}</textarea>
                        @error('notes') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="d-flex flex-wrap gap-2 justify-content-end">
                        <a href="{{ route('equipment.index', ['pestana' => 'configuraciones']) }}" class="btn btn-light border">Cancelar</a>
                        <button type="submit" class="btn btn-danger">{{ $editing ? 'Guardar cambios' : 'Registrar configuración' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
