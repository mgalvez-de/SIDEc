<?php

namespace Tests\Feature;

use App\Models\ArbaciaLarvalStage;
use App\Models\Equipment;
use App\Models\ImageAnalysis;
use App\Models\OpticalCalibration;
use App\Models\OpticalConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pantalla «Equipos y calibraciones» (Configuración › Equipos y calibraciones): equipos, configuraciones
 * ópticas y calibraciones en µm/px. Los análisis se crean subiendo una foto con la API simulada.
 */
class EquipmentManagementTest extends TestCase
{
    use RefreshDatabase;

    private $microscope;
    private $camera;
    private $photos = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['larvas_api.url' => 'http://larvas.test', 'larvas_api.key' => 'clave-de-prueba']);

        $this->microscope = Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-01', 'name' => 'Microscopio triocular']);
        $this->camera = Equipment::create(['type' => 'camera', 'code' => 'EQ-CAM-01', 'name' => 'Cámara Basler']);
    }

    // ===== Ayudas =====

    private function admin()
    {
        return $this->userWithRole('Supervisor');
    }

    private function configuration(array $overrides = []): OpticalConfiguration
    {
        return OpticalConfiguration::create($overrides + [
            'code' => 'OPT-01', 'microscope_id' => $this->microscope->id, 'camera_id' => $this->camera->id,
            'objective_magnification' => '10x',
        ]);
    }

    private function calibrationPayload(array $overrides = []): array
    {
        return array_merge([
            'um_per_px' => '0.345',
            'calibrated_at' => today()->subMonth()->toDateString(),
            'valid_until' => today()->addYear()->toDateString(),
        ], $overrides);
    }

    // Sube una foto a una planilla de Estado Larval nueva, con la API simulada (tests/fixtures/foto_prueba.jpg)
    private function upload(array $fields = [])
    {
        $file = UploadedFile::fake()->createWithContent('foto.jpg', file_get_contents(base_path('tests/fixtures/foto_prueba.jpg')) . 'foto-' . $this->photos++);
        $data = json_decode(file_get_contents(resource_path('fixtures/larvas_api/predict_mixed.json')), true);
        $data['image_metadata']['image_sha256'] = hash_file('sha256', $file->getRealPath());
        Http::fake(['larvas.test/*' => Http::response(json_encode($data), 200)]);

        $bioassay = ArbaciaLarvalStage::create(['sample' => 'M-EQ-' . $this->photos, 'matrix' => 'Agua de mar']);

        return $this->actingAs($this->userWithRole('Analist'))->post(route('arbacia-larval-stage.analyses.store', $bioassay), $fields + [
            'row_key' => '3', 'replica' => 1, 'microscope_id' => $this->microscope->id, 'camera_id' => $this->camera->id,
            'magnification' => '10x', 'fixative' => 'lugol', 'captured_at' => now()->subHour()->format('Y-m-d H:i'),
            'image' => $file,
        ], ['Accept' => 'application/json']);
    }

    // ===== Acceso y menú =====

    public function test_only_supervisor_and_area_manager_open_the_screen_and_see_the_settings_group()
    {
        foreach (['Supervisor', 'Area Manager'] as $role) {
            $this->actingAs($this->userWithRole($role))->get(route('equipment.index'))
                ->assertOk()
                ->assertSee('<title>Equipos y calibraciones · SIDEc</title>', false)
                ->assertSee('aria-label="Ubicación"', false)
                ->assertSee('EQ-MIC-01');
        }

        foreach (['Analist', 'Manager'] as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->get(route('equipment.index'))->assertForbidden();
            $this->actingAs($user)->get(route('equipment.create'))->assertForbidden();
            $this->actingAs($user)->post(route('equipment.store'), ['code' => 'X', 'name' => 'X', 'type' => 'other'])->assertForbidden();
            $this->actingAs($user)->get(route('sample_entries.index'))
                ->assertOk()
                ->assertDontSee('menuConfiguracion')
                ->assertDontSee(route('equipment.index'), false);
        }
        $this->assertDatabaseMissing('equipment', ['code' => 'X']);
    }

    public function test_settings_group_is_open_on_user_and_equipment_pages_only()
    {
        $admin = $this->admin();
        $open = 'id="menuConfiguracion" class="nav flex-column ps-3 mt-1 collapse show"';

        $this->actingAs($admin)->get(route('users.index'))->assertOk()->assertSee($open, false)
            ->assertSee('<a href="' . route('users.index') . '" class="nav-link active">', false);
        $this->actingAs($admin)->get(route('equipment.create'))->assertOk()->assertSee($open, false)
            ->assertSee('<a href="' . route('equipment.index') . '" class="nav-link active">', false);
        $this->actingAs($admin)->get(route('receptions.index'))->assertOk()
            ->assertSee('id="menuConfiguracion"', false)
            ->assertDontSee($open, false);
    }

    // ===== Equipos =====

    public function test_create_and_edit_equipment_with_unique_code_counting_deleted_ones()
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('equipment.store'), [
            'code' => 'EQ-MICRO-01', 'name' => 'Micrómetro de platina', 'type' => 'stage_micrometer', 'brand' => 'Olympus',
        ])->assertRedirect(route('equipment.index'));

        $micrometer = Equipment::where('code', 'EQ-MICRO-01')->firstOrFail();
        $this->assertSame(['stage_micrometer', 'active', 'Olympus', $admin->id], [$micrometer->type, $micrometer->status, $micrometer->brand, (int) $micrometer->created_by]);

        // Código repetido, también contra un equipo borrado
        $this->actingAs($admin)->post(route('equipment.store'), ['code' => 'EQ-MICRO-01', 'name' => 'Otro', 'type' => 'other'])
            ->assertSessionHasErrors('code');
        Equipment::create(['type' => 'other', 'code' => 'EQ-VIEJO', 'name' => 'Borrado'])->delete();
        $this->actingAs($admin)->post(route('equipment.store'), ['code' => 'EQ-VIEJO', 'name' => 'Otro', 'type' => 'other'])
            ->assertSessionHasErrors('code');
        $this->actingAs($admin)->post(route('equipment.store'), ['code' => 'EQ-X', 'name' => 'X', 'type' => 'telescopio'])
            ->assertSessionHasErrors('type');

        // Sin uso, se puede cambiar todo
        $this->actingAs($admin)->put(route('equipment.update', $micrometer), [
            'code' => 'EQ-MICRO-02', 'name' => 'Micrómetro 0,01 mm', 'type' => 'other', 'location' => 'Sala 2',
        ])->assertRedirect(route('equipment.index'));
        $this->assertSame(['EQ-MICRO-02', 'other', 'Sala 2'], [$micrometer->fresh()->code, $micrometer->fresh()->type, $micrometer->fresh()->location]);

        $this->actingAs($admin)->put(route('equipment.update', $micrometer), ['code' => 'EQ-MIC-01', 'name' => 'X', 'type' => 'other'])
            ->assertSessionHasErrors('code');
    }

    public function test_equipment_used_by_an_analysis_keeps_its_code_and_type_but_not_its_name()
    {
        $this->upload()->assertCreated();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('equipment.index'))->assertOk()->assertSeeInOrder(['EQ-MIC-01', 'Microscopio triocular', 'Microscopio']);
        $this->assertSame(1, $this->microscope->analysesCount());
        $this->actingAs($admin)->get(route('equipment.edit', $this->microscope))->assertOk()
            ->assertSee('su código y su tipo no se pueden cambiar');

        $this->actingAs($admin)->put(route('equipment.update', $this->microscope), ['code' => 'EQ-MIC-99', 'name' => 'X'])
            ->assertSessionHasErrors('code');
        $this->actingAs($admin)->put(route('equipment.update', $this->microscope), ['type' => 'camera', 'name' => 'X'])
            ->assertSessionHasErrors('type');

        // Como envía el formulario (sin código ni tipo): cambian los datos descriptivos
        $this->actingAs($admin)->put(route('equipment.update', $this->microscope), ['name' => 'Microscopio Olympus CX23', 'serial_number' => 'S-123'])
            ->assertRedirect(route('equipment.index'));
        $microscope = $this->microscope->fresh();
        $this->assertSame(['EQ-MIC-01', 'microscope', 'Microscopio Olympus CX23', 'S-123'], [$microscope->code, $microscope->type, $microscope->name, $microscope->serial_number]);
    }

    public function test_out_of_service_equipment_is_not_offered_in_the_panel_nor_accepted_on_upload()
    {
        Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-02', 'name' => 'Microscopio de repuesto']);
        $this->actingAs($this->admin())->patch(route('equipment.toggle-status', $this->microscope))
            ->assertSessionHas('success');
        $this->assertSame('out_of_service', $this->microscope->fresh()->status);

        $bioassay = ArbaciaLarvalStage::create(['sample' => 'M-EQ-PANEL', 'matrix' => 'Agua de mar']);
        $this->actingAs($this->userWithRole('Analist'))->get(route('arbacia-larval-stage.edit', $bioassay))
            ->assertOk()
            ->assertSee('EQ-MIC-02')
            ->assertDontSee('EQ-MIC-01');

        $this->upload()->assertJsonValidationErrors('microscope_id');
        $this->assertSame(0, ImageAnalysis::count());

        // De vuelta en servicio
        $this->actingAs($this->admin())->patch(route('equipment.toggle-status', $this->microscope));
        $this->upload()->assertCreated();
    }

    // ===== Configuraciones ópticas =====

    public function test_configuration_needs_an_active_microscope_and_camera_of_the_right_type()
    {
        $admin = $this->admin();
        // El formulario solo ofrece equipos operativos del tipo que corresponde
        $this->actingAs($admin)->get(route('equipment.configuration-create'))->assertOk()
            ->assertSeeInOrder(['id="microscope_id"', 'EQ-MIC-01', 'id="camera_id"', 'EQ-CAM-01'], false);
        $payload = ['code' => 'OPT-MIC01-10X','microscope_id' => $this->microscope->id, 'camera_id' => $this->camera->id, 'objective_magnification' => '10x', 'adapter' => 'C-mount'];

        $this->actingAs($admin)->post(route('equipment.configuration-store'), ['microscope_id' => $this->camera->id, 'camera_id' => $this->microscope->id] + $payload)
            ->assertSessionHasErrors(['microscope_id', 'camera_id']);

        $this->camera->update(['status' => 'out_of_service']);
        $this->actingAs($admin)->post(route('equipment.configuration-store'), $payload)->assertSessionHasErrors('camera_id');
        $this->camera->update(['status' => 'active']);

        $this->actingAs($admin)->post(route('equipment.configuration-store'), $payload)
            ->assertRedirect(route('equipment.index', ['pestana' => 'configuraciones']));
        $configuration = OpticalConfiguration::where('code', 'OPT-MIC01-10X')->firstOrFail();
        $this->assertSame(['active', 'C-mount'], [$configuration->status, $configuration->adapter]);

        $this->actingAs($admin)->post(route('equipment.configuration-store'), $payload)->assertSessionHasErrors('code');

        $this->actingAs($admin)->get(route('equipment.index', ['pestana' => 'configuraciones']))
            ->assertOk()->assertSee('OPT-MIC01-10X')->assertSee('Sin calibración vigente');
    }

    public function test_used_configuration_keeps_microscope_camera_and_magnification()
    {
        $admin = $this->admin();
        $configuration = $this->configuration();
        $otherCamera = Equipment::create(['type' => 'camera', 'code' => 'EQ-CAM-02', 'name' => 'Otra cámara']);

        // Sin uso, se puede cambiar
        $this->actingAs($admin)->put(route('equipment.configuration-update', $configuration), [
            'code' => 'OPT-01', 'microscope_id' => $this->microscope->id, 'camera_id' => $otherCamera->id, 'objective_magnification' => '4x',
        ])->assertSessionHasNoErrors();
        $this->assertSame([$otherCamera->id, '4x'], [(int) $configuration->fresh()->camera_id, $configuration->fresh()->objective_magnification]);

        // Con una calibración ya está en uso
        $configuration->calibrations()->create($this->calibrationPayload());
        $this->actingAs($admin)->get(route('equipment.configuration-edit', $configuration))->assertOk()
            ->assertSee('no se pueden cambiar')->assertDontSee('name="microscope_id"', false);
        foreach (['microscope_id' => Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-02', 'name' => 'Otro'])->id,
                  'camera_id' => $this->camera->id, 'objective_magnification' => '10x', 'code' => 'OPT-02'] as $field => $value) {
            $this->actingAs($admin)->put(route('equipment.configuration-update', $configuration), [$field => $value])
                ->assertSessionHasErrors($field);
        }

        // Como envía el formulario: solo adaptador y notas
        $this->actingAs($admin)->put(route('equipment.configuration-update', $configuration), ['adapter' => 'C-mount 0,5x', 'notes' => 'Revisada'])
            ->assertSessionHasNoErrors();
        $configuration = $configuration->fresh();
        $this->assertSame([$otherCamera->id, '4x', 'C-mount 0,5x'], [(int) $configuration->camera_id, $configuration->objective_magnification, $configuration->adapter]);
    }

    public function test_retired_configuration_is_not_offered_in_the_panel()
    {
        $configuration = $this->configuration();
        $this->actingAs($this->admin())->patch(route('equipment.configuration-toggle-status', $configuration))->assertSessionHas('success');
        $this->assertSame('retired', $configuration->fresh()->status);

        $bioassay = ArbaciaLarvalStage::create(['sample' => 'M-EQ-RET', 'matrix' => 'Agua de mar']);
        $this->actingAs($this->userWithRole('Analist'))->get(route('arbacia-larval-stage.edit', $bioassay))
            ->assertOk()->assertDontSee('OPT-01');
        $this->upload(['optical_configuration_id' => $configuration->id])->assertJsonValidationErrors('optical_configuration_id');

        // No se reactiva con la cámara fuera de servicio
        $this->camera->update(['status' => 'out_of_service']);
        $this->actingAs($this->admin())->patch(route('equipment.configuration-toggle-status', $configuration))->assertSessionHas('error');
        $this->assertSame('retired', $configuration->fresh()->status);
    }

    // ===== Calibraciones =====

    public function test_calibration_validation()
    {
        $admin = $this->admin();
        $configuration = $this->configuration();
        $store = fn (array $overrides) => $this->actingAs($admin)->post(route('equipment.calibration-store', $configuration), $this->calibrationPayload($overrides));

        $store(['um_per_px' => '0'])->assertSessionHasErrors('um_per_px');
        $store(['um_per_px' => '-0.5'])->assertSessionHasErrors('um_per_px');
        $store(['um_per_px' => '0.1234567'])->assertSessionHasErrors('um_per_px');
        $store(['calibrated_at' => today()->addDay()->toDateString()])->assertSessionHasErrors('calibrated_at');
        $store(['valid_until' => today()->subMonth()->toDateString()])->assertSessionHasErrors('valid_until');
        $store(['reference_equipment_id' => $this->camera->id])->assertSessionHasErrors('reference_equipment_id');
        $this->assertSame(0, OpticalCalibration::count());

        $micrometer = Equipment::create(['type' => 'stage_micrometer', 'code' => 'EQ-MICRO-01', 'name' => 'Micrómetro']);
        $store(['um_per_px' => '0.123456', 'reference_equipment_id' => $micrometer->id, 'notes' => 'Con micrómetro de 0,01 mm'])
            ->assertRedirect(route('equipment.index', ['pestana' => 'calibraciones']));

        $calibration = OpticalCalibration::sole();
        $this->actingAs($admin)->get(route('equipment.calibration-create', $configuration))->assertOk()->assertSee('EQ-MICRO-01');
        $this->actingAs($admin)->get(route('equipment.calibration-edit', $calibration))->assertOk()->assertSee('value="0.123456"', false);
        $this->assertSame([0.123456, $micrometer->id, $admin->id], [$calibration->um_per_px, (int) $calibration->reference_equipment_id, (int) $calibration->performed_by]);

        $this->actingAs($admin)->get(route('equipment.index', ['pestana' => 'calibraciones']))
            ->assertOk()->assertSee('0,123456')->assertSee('EQ-MICRO-01')->assertSee($admin->name)->assertSee('Corregir');
    }

    public function test_calibration_used_by_an_analysis_is_not_edited_and_a_new_one_becomes_current()
    {
        $admin = $this->admin();
        $configuration = $this->configuration();
        $old = $configuration->calibrations()->create($this->calibrationPayload(['calibrated_at' => today()->subMonths(2)->toDateString()]));

        // Sin uso se puede corregir
        $this->actingAs($admin)->put(route('equipment.calibration-update', $old), $this->calibrationPayload(['calibrated_at' => today()->subMonths(2)->toDateString(), 'um_per_px' => '0.5']))
            ->assertSessionHas('success');
        $this->assertSame(0.5, $old->fresh()->um_per_px);

        // Un análisis mide en µm con ella
        $this->upload(['optical_configuration_id' => $configuration->id, 'requested_um' => 1])->assertCreated();
        $this->assertSame($old->id, (int) ImageAnalysis::sole()->optical_calibration_id);

        $this->actingAs($admin)->get(route('equipment.calibration-edit', $old))->assertSessionHas('error');
        $this->actingAs($admin)->put(route('equipment.calibration-update', $old), $this->calibrationPayload(['um_per_px' => '0.9']))
            ->assertSessionHas('error');
        $this->assertSame(0.5, $old->fresh()->um_per_px);
        $this->actingAs($admin)->get(route('equipment.index', ['pestana' => 'calibraciones']))->assertOk()->assertSee('No editable');

        // Una calibración nueva, más reciente, pasa a ser la vigente
        $this->actingAs($admin)->post(route('equipment.calibration-store', $configuration), $this->calibrationPayload(['calibrated_at' => today()->toDateString(), 'um_per_px' => '0.75']))
            ->assertSessionHas('success');
        $this->assertSame(0.75, $configuration->calibrationValidAt(today())->um_per_px);
        $this->assertSame($old->id, $configuration->calibrationValidAt(today()->subMonth())->id);
        $this->actingAs($admin)->get(route('equipment.index', ['pestana' => 'configuraciones']))->assertOk()->assertSee('0,750000 µm/px', false);
    }
}
