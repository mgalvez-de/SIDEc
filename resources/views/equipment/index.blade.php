{{--
    Equipos y calibraciones (Supervisor y Jefe de Área): tres pestañas, Equipos, Configuraciones ópticas y
    Calibraciones. Se abre en la pestaña de ?pestana= (los formularios vuelven a la suya). No hay botón de
    borrar: lo que deja de usarse se da de baja con el estado, y lo que ya usó un análisis se conserva.
--}}
@extends('layouts.app')

@section('content')
    <div class="container">
        <h1 class="text-secondary mb-4" style="font-weight: 500;">
            <i class="bi bi-camera me-2"></i>Equipos y calibraciones
        </h1>

        <ul class="nav nav-tabs mb-3" role="tablist">
            @foreach (['equipos' => ['Equipos', 'bi-tools'], 'configuraciones' => ['Configuraciones ópticas', 'bi-sliders'],
                       'calibraciones' => ['Calibraciones', 'bi-rulers']] as $key => [$label, $icon])
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link {{ $tab === $key ? 'active' : '' }}" id="tab-{{ $key }}"
                        data-bs-toggle="tab" data-bs-target="#pane-{{ $key }}" role="tab" aria-controls="pane-{{ $key }}"
                        aria-selected="{{ $tab === $key ? 'true' : 'false' }}">
                        <i class="bi {{ $icon }} me-1"></i>{{ $label }}
                    </button>
                </li>
            @endforeach
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade {{ $tab === 'equipos' ? 'show active' : '' }}" id="pane-equipos" role="tabpanel" aria-labelledby="tab-equipos">
                @include('equipment._equipment_tab')
            </div>
            <div class="tab-pane fade {{ $tab === 'configuraciones' ? 'show active' : '' }}" id="pane-configuraciones" role="tabpanel" aria-labelledby="tab-configuraciones">
                @include('equipment._configurations_tab')
            </div>
            <div class="tab-pane fade {{ $tab === 'calibraciones' ? 'show active' : '' }}" id="pane-calibraciones" role="tabpanel" aria-labelledby="tab-calibraciones">
                @include('equipment._calibrations_tab')
            </div>
        </div>
    </div>
@endsection
