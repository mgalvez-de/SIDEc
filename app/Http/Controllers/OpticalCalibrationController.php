<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\OpticalCalibration;
use App\Models\OpticalConfiguration;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Calibraciones en µm por píxel de una configuración óptica (17025, 6.5). La vigente en una fecha la
 * decide OpticalConfiguration::calibrationValidAt(). Una calibración que ya usó un análisis no se edita
 * ni se borra: para cambiar su valor se registra una nueva.
 */
class OpticalCalibrationController extends Controller
{
    private const USED = 'Esa calibración ya la usó un análisis: no se puede editar. Para cambiar el valor, registra una nueva.';

    public function create(OpticalConfiguration $configuration)
    {
        return $this->form($configuration, new OpticalCalibration());
    }

    public function store(Request $request, OpticalConfiguration $configuration)
    {
        $validated = $request->validate($this->rules(), $this->messages());

        $configuration->calibrations()->create($validated + ['performed_by' => $request->user()->id]);

        return $this->toList('Calibración registrada correctamente.');
    }

    public function edit(OpticalCalibration $calibration)
    {
        if ($calibration->analyses()->exists()) {
            return $this->toList(self::USED, 'error');
        }

        return $this->form($calibration->opticalConfiguration, $calibration);
    }

    public function update(Request $request, OpticalCalibration $calibration)
    {
        if ($calibration->analyses()->exists()) {
            return $this->toList(self::USED, 'error');
        }

        $calibration->update($request->validate($this->rules(), $this->messages()));

        return $this->toList('Calibración corregida correctamente.');
    }

    private function form(OpticalConfiguration $configuration, OpticalCalibration $calibration)
    {
        return view('equipment.calibration-form', [
            'configuration' => $configuration,
            'calibration'   => $calibration,
            'micrometers'   => Equipment::active()->ofType('stage_micrometer')->orderBy('code')->get(),
        ]);
    }

    private function toList(string $message, string $type = 'success')
    {
        return redirect()->route('equipment.index', ['pestana' => 'calibraciones'])->with($type, $message);
    }

    private function rules(): array
    {
        return [
            // El campo usa decimal-comma.js: se escribe con coma y llega con punto
            'um_per_px'              => ['required', 'numeric', 'gt:0', 'max:999999', 'regex:/^\d+(\.\d{1,6})?$/'],
            'calibrated_at'          => 'required|date_format:Y-m-d|before_or_equal:today',
            'valid_until'            => 'required|date_format:Y-m-d|after:calibrated_at',
            'reference_equipment_id' => ['nullable', Rule::exists('equipment', 'id')
                ->where('type', 'stage_micrometer')->where('status', 'active')->whereNull('deleted_at')],
            'notes'                  => 'nullable|string|max:2000',
        ];
    }

    private function messages(): array
    {
        return [
            'required'                      => 'Este campo es obligatorio.',
            'um_per_px.numeric'             => 'Ingresa un número válido.',
            'um_per_px.gt'                  => 'Debe ser mayor que 0.',
            'um_per_px.max'                 => 'Es demasiado grande.',
            'um_per_px.regex'               => 'Usa hasta 6 decimales.',
            'date_format'                   => 'Ingresa una fecha válida.',
            'calibrated_at.before_or_equal' => 'La fecha de calibración no puede ser futura.',
            'valid_until.after'             => 'Debe ser posterior a la fecha de calibración.',
            'reference_equipment_id.exists' => 'Elige un micrómetro de platina operativo.',
            'notes.max'                     => 'Es demasiado largo.',
        ];
    }
}
