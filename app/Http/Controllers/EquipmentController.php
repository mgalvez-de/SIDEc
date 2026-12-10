<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\OpticalConfiguration;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pantalla «Equipos y calibraciones» (Supervisor y Jefe de Área): el listado con sus tres pestañas y los
 * equipos del laboratorio. Nada se borra: lo que deja de usarse se da de baja con el estado, y un equipo
 * que ya usó un análisis, una configuración o una calibración conserva su código y su tipo (17025, 6.4).
 */
class EquipmentController extends Controller
{
    private const TABS = ['equipos', 'configuraciones', 'calibraciones'];

    public function index(Request $request)
    {
        $type = array_key_exists($request->query('tipo'), Equipment::TYPES) ? $request->query('tipo') : null;
        $status = array_key_exists($request->query('estado'), Equipment::STATUSES) ? $request->query('estado') : null;
        $tab = in_array($request->query('pestana'), self::TABS, true) ? $request->query('pestana') : 'equipos';

        $equipment = Equipment::query()
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->orderBy('type')->orderBy('code')
            ->get();

        $configurations = OpticalConfiguration::with([
                'microscope', 'camera',
                'calibrations' => fn ($query) => $query->with(['performer', 'referenceEquipment'])->withCount('analyses')
                    ->orderByDesc('calibrated_at')->orderByDesc('id'),
            ])
            ->orderBy('code')
            ->get();

        return view('equipment.index', compact('equipment', 'configurations', 'type', 'status', 'tab'));
    }

    public function create()
    {
        return view('equipment.form', ['equipment' => new Equipment(), 'locked' => false]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(), $this->messages());

        Equipment::create($validated + ['status' => 'active', 'created_by' => $request->user()->id]);

        return redirect()->route('equipment.index')->with('success', 'Equipo registrado correctamente.');
    }

    public function edit(Equipment $equipment)
    {
        return view('equipment.form', ['equipment' => $equipment, 'locked' => $equipment->isInUse()]);
    }

    public function update(Request $request, Equipment $equipment)
    {
        $locked = $equipment->isInUse();
        $validated = $request->validate($this->rules($equipment, $locked), $this->messages($locked));

        $equipment->update($validated);

        return redirect()->route('equipment.index')->with('success', 'Equipo actualizado correctamente.');
    }

    public function toggleStatus(Equipment $equipment)
    {
        $equipment->update(['status' => $equipment->status === 'active' ? 'out_of_service' : 'active']);

        return back()->with('success', $equipment->status === 'active' ? 'Equipo de vuelta en servicio.' : 'Equipo dado de baja (fuera de servicio).');
    }

    // Con el equipo en uso, el código y el tipo solo se aceptan si no cambian (el formulario no los envía)
    private function rules(?Equipment $equipment = null, bool $locked = false): array
    {
        return [
            'code' => $locked
                ? ['sometimes', Rule::in([$equipment->code])]
                // La tabla completa, contando los equipos borrados: un código no se reutiliza
                : ['required', 'string', 'max:50', Rule::unique('equipment', 'code')->ignore($equipment)],
            'type' => $locked
                ? ['sometimes', Rule::in([$equipment->type])]
                : ['required', Rule::in(array_keys(Equipment::TYPES))],
            'name'          => 'required|string|max:255',
            'brand'         => 'nullable|string|max:255',
            'model'         => 'nullable|string|max:255',
            'serial_number' => 'nullable|string|max:255',
            'location'      => 'nullable|string|max:255',
            'notes'         => 'nullable|string|max:2000',
        ];
    }

    private function messages(bool $locked = false): array
    {
        return [
            'required'    => 'Este campo es obligatorio.',
            'max'         => 'Es demasiado largo.',
            'code.unique' => 'Ya existe un equipo con ese código (también cuentan los dados de baja).',
            'code.in'     => 'Este equipo ya se usó: su código no se puede cambiar.',
            'type.in'     => $locked ? 'Este equipo ya se usó: su tipo no se puede cambiar.' : 'Selecciona un tipo válido.',
        ];
    }
}
