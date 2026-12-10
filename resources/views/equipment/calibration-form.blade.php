{{--
    Registrar una calibración de una configuración óptica, o corregirla mientras ningún análisis la use.
    El campo µm/px es type="number": decimal-comma.js lo muestra con coma y lo envía con punto.
--}}
@extends('layouts.app')

@section('content')
    @php $editing = $calibration->exists; @endphp
    <div class="container" style="max-width: 720px;">
        <h1 class="text-secondary mb-1" style="font-weight: 500;">
            <i class="bi bi-rulers me-2"></i>{{ $editing ? 'Corregir calibración' : 'Registrar calibración' }}
        </h1>
        <p class="text-muted mb-4">
            {{ $configuration->label() }} · {{ $configuration->microscope->label() }} · {{ $configuration->camera->label() }}
        </p>

        <div class="card shadow-sm border-0">
            <div class="card-body">
                <form action="{{ $editing ? route('equipment.calibration-update', $calibration) : route('equipment.calibration-store', $configuration) }}" method="POST"
                    data-confirm="{{ $editing ? '¿Guardar la corrección?' : '¿Registrar la calibración?' }}"
                    data-confirm-text="Mientras ningún análisis la use se puede corregir; después, para cambiar el valor hay que registrar una nueva."
                    data-confirm-icon="question" data-confirm-color="#198754"
                    data-confirm-button="{{ $editing ? 'Sí, guardar' : 'Sí, registrar' }}">
                    @csrf
                    @if ($editing)
                        @method('PUT')
                    @endif

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="um_per_px" class="form-label">µm por píxel</label>
                            <input type="number" id="um_per_px" name="um_per_px" step="0.000001" min="0.000001" placeholder="ej. 0,345"
                                class="form-control @error('um_per_px') is-invalid @enderror"
                                value="{{ old('um_per_px', $calibration->um_per_px) }}" required>
                            @error('um_per_px') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <div class="form-text">Mayor que 0, hasta 6 decimales.</div>
                        </div>
                        <div class="col-md-4">
                            <label for="calibrated_at" class="form-label">Fecha de calibración</label>
                            <input type="date" id="calibrated_at" name="calibrated_at" max="{{ today()->toDateString() }}"
                                class="form-control @error('calibrated_at') is-invalid @enderror"
                                value="{{ old('calibrated_at', optional($calibration->calibrated_at)->toDateString()) }}" required>
                            @error('calibrated_at') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-4">
                            <label for="valid_until" class="form-label">Vigente hasta</label>
                            <input type="date" id="valid_until" name="valid_until"
                                class="form-control @error('valid_until') is-invalid @enderror"
                                value="{{ old('valid_until', optional($calibration->valid_until)->toDateString()) }}" required>
                            @error('valid_until') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="reference_equipment_id" class="form-label">Micrómetro de referencia <span class="text-muted small">(opcional)</span></label>
                        <select id="reference_equipment_id" name="reference_equipment_id" class="form-select @error('reference_equipment_id') is-invalid @enderror">
                            <option value="">Sin indicar</option>
                            @foreach ($micrometers as $micrometer)
                                <option value="{{ $micrometer->id }}" {{ (int) old('reference_equipment_id', $calibration->reference_equipment_id) === $micrometer->id ? 'selected' : '' }}>
                                    {{ $micrometer->label() }}
                                </option>
                            @endforeach
                        </select>
                        @error('reference_equipment_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        @if ($micrometers->isEmpty())
                            <div class="form-text">No hay micrómetros de platina operativos registrados.</div>
                        @endif
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label">Notas <span class="text-muted small">(opcional)</span></label>
                        <textarea id="notes" name="notes" rows="3" maxlength="2000"
                            class="form-control @error('notes') is-invalid @enderror">{{ old('notes', $calibration->notes) }}</textarea>
                        @error('notes') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="d-flex flex-wrap gap-2 justify-content-end">
                        <a href="{{ route('equipment.index', ['pestana' => 'calibraciones']) }}" class="btn btn-light border">Cancelar</a>
                        <button type="submit" class="btn btn-danger">{{ $editing ? 'Guardar corrección' : 'Registrar calibración' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
