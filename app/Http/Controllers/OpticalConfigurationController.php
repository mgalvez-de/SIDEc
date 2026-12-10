<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\OpticalConfiguration;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Configuraciones ópticas (microscopio + cámara + aumento), la unidad que se calibra en µm/px (17025, 6.5).
 * Una configuración que ya usó un análisis o que tiene calibraciones conserva su código, microscopio,
 * cámara y aumento; solo cambian su adaptador y sus notas. No se borran: se retiran con el estado.
 */
class OpticalConfigurationController extends Controller
{
    public function create()
    {
        return $this->form(new OpticalConfiguration(), false);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(), $this->messages());

        OpticalConfiguration::create($validated + ['status' => 'active']);

        return $this->toList('Configuración óptica registrada correctamente.');
    }

    public function edit(OpticalConfiguration $configuration)
    {
        return $this->form($configuration, $configuration->isInUse());
    }

    public function update(Request $request, OpticalConfiguration $configuration)
    {
        $locked = $configuration->isInUse();
        $validated = $request->validate($this->rules($configuration, $locked), $this->messages());

        $configuration->update($validated);

        return $this->toList('Configuración óptica actualizada correctamente.');
    }

    public function toggleStatus(OpticalConfiguration $configuration)
    {
        if ($configuration->status === 'active') {
            $configuration->update(['status' => 'retired']);

            return back()->with('success', 'Configuración óptica retirada.');
        }

        // Volver a usarla solo tiene sentido con su microscopio y su cámara en servicio
        if ($configuration->microscope->status !== 'active' || $configuration->camera->status !== 'active') {
            return back()->with('error', 'No se puede reactivar: su microscopio o su cámara está fuera de servicio.');
        }

        $configuration->update(['status' => 'active']);

        return back()->with('success', 'Configuración óptica reactivada.');
    }

    private function form(OpticalConfiguration $configuration, bool $locked)
    {
        return view('equipment.configuration-form', [
            'configuration' => $configuration,
            'locked'        => $locked,
            'microscopes'   => Equipment::active()->ofType('microscope')->orderBy('code')->get(),
            'cameras'       => Equipment::active()->ofType('camera')->orderBy('code')->get(),
        ]);
    }

    private function toList(string $message)
    {
        return redirect()->route('equipment.index', ['pestana' => 'configuraciones'])->with('success', $message);
    }

    // Con la configuración en uso, el código, los equipos y el aumento solo se aceptan si no cambian
    private function rules(?OpticalConfiguration $configuration = null, bool $locked = false): array
    {
        $equipment = fn (string $type) => ['required', Rule::exists('equipment', 'id')
            ->where('type', $type)->where('status', 'active')->whereNull('deleted_at')];
        $unchanged = fn (string $field) => ['sometimes', Rule::in([(string) $configuration->{$field}])];

        return [
            'code' => $locked ? $unchanged('code')
                : ['required', 'string', 'max:50', Rule::unique('optical_configurations', 'code')->ignore($configuration)],
            'microscope_id'           => $locked ? $unchanged('microscope_id') : $equipment('microscope'),
            'camera_id'               => $locked ? $unchanged('camera_id') : $equipment('camera'),
            'objective_magnification' => $locked ? $unchanged('objective_magnification') : 'required|string|max:20',
            'adapter'                 => 'nullable|string|max:255',
            'notes'                   => 'nullable|string|max:2000',
        ];
    }

    private function messages(): array
    {
        $used = 'Esta configuración ya se usó o tiene calibraciones: ';

        return [
            'required'                   => 'Este campo es obligatorio.',
            'max'                        => 'Es demasiado largo.',
            'code.unique'                => 'Ya existe una configuración óptica con ese código.',
            'code.in'                    => $used . 'su código no se puede cambiar.',
            'microscope_id.exists'       => 'Elige un microscopio operativo.',
            'microscope_id.in'           => $used . 'su microscopio no se puede cambiar.',
            'camera_id.exists'           => 'Elige una cámara operativa.',
            'camera_id.in'               => $used . 'su cámara no se puede cambiar.',
            'objective_magnification.in' => $used . 'su aumento no se puede cambiar (si cambia, es otra configuración).',
        ];
    }
}
