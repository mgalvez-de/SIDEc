<?php

namespace Tests\Feature;

use App\Models\ArbaciaLarvalStage;
use App\Models\Equipment;
use App\Models\ImageAnalysis;
use App\Models\ReceptionTemplate;
use App\Models\SampleEntry;
use App\Models\Template;
use App\Services\ArbaciaReplicaCounts;
use App\Services\ArbaciaReplicaExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * CSV de conteos por réplica (botón «Descargar CSV» del modal «Indicadores IA»).
 * La API se simula con Http::fake() y los fixtures de resources/fixtures/larvas_api.
 * predict_mixed: detecciones 1–12 y 29 pluteus (13), 13–28 otro (16), total 29; modelo
 * larvas_v1_yolo11n_seg_640.onnx (7e04090e…).
 *
 * Escenario (scenario()), bioensayo M-ARB-1 con inicio el 20-11-2026 09:30 y la fila 3 a 6.25%:
 *   fila 3, réplica 1: A revisada (reclasifica 13 a pluteus y descarta 14, otro) → IA 13 / 29, planilla 14 / 28;
 *     F, fallida, en la misma réplica: no suma.
 *   control, réplica 2: P reemplazada por Q, vigente y sin revisar → IA y planilla 13 / 29.
 *   control, réplica 3: V anulada, única foto: la réplica no aparece.
 */
class ArbaciaReplicaExportTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private const HEADER = 'bioensayo_id;ensayo;fecha_ensayo;validado_el;fila;fila_nombre;concentracion;replica;'
        . 'ia_pluteus;ia_total;ia_porcentaje;planilla_pluteus;planilla_total;planilla_porcentaje;'
        . 'fotos_vigentes;fotos_revisadas;modelo';

    private const MODEL_V1 = 'larvas_v1_yolo11n_seg_640.onnx (7e04090e)';

    private $microscope;
    private $camera;
    private $photos = 0;
    private static $jpeg;

    /** @var bool la API simulada responde 503 */
    private $apiDown = false;

    /** @var array|null model_info que la API simulada pone en lugar del del fixture */
    private $modelInfo = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['larvas_api.url' => 'http://larvas.test', 'larvas_api.key' => 'clave-de-prueba']);
        Carbon::setTestNow('2026-12-02 10:15:00');

        $this->microscope = Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-01', 'name' => 'Microscopio']);
        $this->camera = Equipment::create(['type' => 'camera', 'code' => 'EQ-CAM-01', 'name' => 'Cámara']);

        // Responde predict_mixed con el hash de la foto que llega (o 503 si $apiDown)
        Http::fake(function ($request) {
            if ($this->apiDown) {
                return Http::response($this->fixtureRaw('error_503'), 503);
            }
            $contents = collect($request->data())->firstWhere('name', 'file')['contents'];
            $data = json_decode($this->fixtureRaw('predict_mixed'), true);
            $data['model_info'] = ($this->modelInfo ?? []) + $data['model_info'];
            $data['image_metadata']['image_sha256'] = hash('sha256', is_resource($contents) ? stream_get_contents($contents, -1, 0) : (string) $contents);

            return Http::response(json_encode($data), 200);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ===== Ayudas =====

    // JPG sintético de 640 × 512 con un sufijo único (otro SHA-256 en cada foto)
    private function photo(): UploadedFile
    {
        self::$jpeg ??= file_get_contents(base_path('tests/fixtures/foto_prueba.jpg'));

        return UploadedFile::fake()->createWithContent('foto.jpg', self::$jpeg . 'foto-' . $this->photos++);
    }

    private function fixtureRaw(string $name): string
    {
        return file_get_contents(resource_path("fixtures/larvas_api/{$name}.json"));
    }

    private function fields(string $rowKey, int $replica): array
    {
        return [
            'row_key' => $rowKey,
            'replica' => $replica,
            'microscope_id' => $this->microscope->id,
            'camera_id' => $this->camera->id,
            'magnification' => '10x',
            'fixative' => 'lugol',
        ];
    }

    private function larval(array $attributes = []): ArbaciaLarvalStage
    {
        return ArbaciaLarvalStage::create($attributes + [
            'sample' => 'M-ARB-1',
            'matrix' => 'Agua de mar',
            'bioassay_start' => '2026-11-20 09:30:00',
            'rows_data' => ['3' => ['concentration' => '6.25%']],
        ]);
    }

    private function upload($user, $bioassay, string $rowKey, int $replica): ImageAnalysis
    {
        $this->actingAs($user)
            ->post(route('arbacia-larval-stage.analyses.store', $bioassay), $this->fields($rowKey, $replica) + ['image' => $this->photo()], self::JSON)
            ->assertCreated();

        return ImageAnalysis::latest('id')->first();
    }

    // Arma el escenario descrito arriba y devuelve el bioensayo
    private function scenario(array $attributes = []): ArbaciaLarvalStage
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval($attributes);

        $a = $this->upload($analist, $bioassay, '3', 1);
        $this->actingAs($analist)->postJson(route('arbacia-larval-stage.analyses.review', $a), [
            'reason' => 'Revisión al microscopio',
            'items' => [
                ['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus'],
                ['action' => 'discard', 'instance_id' => 14],
            ],
        ])->assertCreated();

        $this->apiDown = true;
        $this->upload($analist, $bioassay, '3', 1);
        $this->apiDown = false;

        $p = $this->upload($analist, $bioassay, 'control', 2);
        $this->actingAs($analist)->post(route('arbacia-larval-stage.analyses.supersede', $p),
            $this->fields('control', 2) + ['image' => $this->photo(), 'reason' => 'Foto desenfocada'], self::JSON)->assertCreated();

        $v = $this->upload($analist, $bioassay, 'control', 3);
        $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $v), ['reason' => 'Réplica equivocada'])->assertOk();

        return $bioassay;
    }

    private function download($user, ArbaciaLarvalStage $bioassay)
    {
        return $this->actingAs($user)->get(route('arbacia-larval-stage.analyses.csv', $bioassay));
    }

    // Contenido del CSV descargado, sin el BOM, separado en líneas (sin la última, vacía)
    private function lines($response): array
    {
        $content = $response->assertOk()->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $content);
        $this->assertStringEndsWith("\r\n", $content);

        return explode("\r\n", substr($content, 3, -2));
    }

    private function page($user, ArbaciaLarvalStage $bioassay)
    {
        return $this->actingAs($user)->get(route('arbacia-larval-stage.edit', $bioassay))->assertOk();
    }

    // ===== Contenido =====

    public function test_csv_has_one_line_per_replica_with_ai_and_sheet_counts()
    {
        $bioassay = $this->scenario();
        ArbaciaLarvalStage::whereKey($bioassay->id)->update(['validated_at' => '2026-11-22 16:05:00']);
        $id = $bioassay->id;

        // Calculado a mano. Control r2: Q sin revisar → IA y planilla 13 / 29 = 44,83 %.
        // Fila 3 r1: A, IA 13 / 29 = 44,83 %; revisada (+1 pluteus, −1 otro) → 14 / 28 = 50,00 %.
        // F (fallida), P (reemplazada) y V (anulada, control r3) no aparecen.
        $this->assertSame([
            self::HEADER,
            "{$id};M-ARB-1;2026-11-20 09:30;2026-11-22 16:05;control;Control;;2;13;29;44,83;13;29;44,83;1;0;" . self::MODEL_V1,
            "{$id};M-ARB-1;2026-11-20 09:30;2026-11-22 16:05;3;Fila 3;6.25%;1;13;29;44,83;14;28;50,00;1;1;" . self::MODEL_V1,
        ], $this->lines($this->download($this->userWithRole('Supervisor'), $bioassay)));
    }

    public function test_sheet_counts_are_the_same_as_replica_counts()
    {
        $bioassay = $this->scenario();
        $totals = app(ArbaciaReplicaCounts::class)->totals($bioassay);

        $rows = app(ArbaciaReplicaExport::class)->rows($bioassay, 'arbacia-larval-stage');
        $this->assertCount(count($totals), $rows);
        foreach ($rows as $row) {
            $replica = $totals["{$row['fila']}|{$row['replica']}"];
            $this->assertSame(
                [(string) $replica['larva'], (string) $replica['total'], number_format($replica['percent'], 2, ',', ''), (string) $replica['photos'], (string) $replica['reviewed']],
                [$row['planilla_pluteus'], $row['planilla_total'], $row['planilla_porcentaje'], $row['fotos_vigentes'], $row['fotos_revisadas']]
            );
        }
    }

    public function test_replica_with_photos_of_two_models_lists_both()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval(['bioassay_start' => null]);

        $this->upload($analist, $bioassay, '1', 1);
        $this->modelInfo = [
            'model_file' => 'larvas_v2_yolo26n_seg_640.onnx',
            'model_sha256' => '07322a4d' . str_repeat('0', 56),
        ];
        $this->upload($analist, $bioassay, '1', 1);

        // 2 fotos × 13 / 29 = 26 / 58 = 44,83 %; sin fecha de inicio ni validación; la fila 1 sin concentración
        $this->assertSame([
            self::HEADER,
            "{$bioassay->id};M-ARB-1;;;1;Fila 1;;1;26;58;44,83;26;58;44,83;2;0;"
                . self::MODEL_V1 . ' + larvas_v2_yolo26n_seg_640.onnx (07322a4d)',
        ], $this->lines($this->download($this->userWithRole('Area Manager'), $bioassay)));
    }

    // ===== Formato =====

    public function test_file_format_for_spanish_excel()
    {
        $bioassay = $this->scenario(['sample' => 'M-2026/012']);

        $response = $this->download($this->userWithRole('Supervisor'), $bioassay)->assertOk();
        $content = $response->streamedContent();

        $this->assertSame("\xEF\xBB\xBF", substr($content, 0, 3)); // BOM UTF-8
        $this->assertStringContainsString('44,83', $content);
        $this->assertStringNotContainsString('44.83', $content);
        $this->assertSame(substr_count($content, "\n"), substr_count($content, "\r\n")); // solo CRLF
        foreach (array_slice($this->lines($response), 1) as $line) {
            $this->assertCount(count(ArbaciaReplicaExport::COLUMNS), explode(';', $line));
        }

        $this->assertStringStartsWith('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('charset=UTF-8', $response->headers->get('Content-Type'));
        // La «/» del código de muestra no puede ir en el nombre del archivo
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString('filename=conteos_ia_M-2026_012_2026-12-02.csv', $disposition);
    }

    public function test_values_with_separator_or_quotes_are_quoted()
    {
        $bioassay = $this->larval(['rows_data' => ['2' => ['concentration' => '1;2 "mg/L"']]]);
        $this->upload($this->userWithRole('Analist'), $bioassay, '2', 1);

        $rows = $this->lines($this->download($this->userWithRole('Supervisor'), $bioassay));
        $this->assertStringContainsString(';Fila 2;"1;2 ""mg/L""";1;', $rows[1]);
    }

    // ===== Permisos y botón =====

    public function test_supervisor_and_area_manager_download_and_see_the_button()
    {
        $bioassay = $this->scenario();

        foreach (['Supervisor', 'Area Manager'] as $role) {
            $user = $this->userWithRole($role);
            $this->download($user, $bioassay)->assertOk();
            $this->page($user, $bioassay)
                ->assertSee(route('arbacia-larval-stage.analyses.csv', $bioassay), false)
                ->assertSee('Descargar CSV')
                ->assertSee('bi-filetype-csv', false)
                ->assertSee('Conteos por réplica para comparar con el conteo manual (sin nombres de archivo ni datos de clientes).');
        }
    }

    public function test_analist_and_manager_get_403_and_do_not_see_the_button()
    {
        $bioassay = $this->scenario();

        foreach (['Analist', 'Manager'] as $role) {
            $user = $this->userWithRole($role);
            $this->download($user, $bioassay)->assertForbidden();
            $this->page($user, $bioassay)
                ->assertSee('Indicadores IA')
                ->assertDontSee(route('arbacia-larval-stage.analyses.csv', $bioassay), false)
                ->assertDontSee('Descargar CSV');
        }
    }

    public function test_unknown_bioassay_is_404()
    {
        $this->actingAs($this->userWithRole('Supervisor'))
            ->get(route('arbacia-larval-stage.analyses.csv', 999))
            ->assertNotFound();
    }

    // ===== Datos de clientes =====

    public function test_csv_has_no_client_data()
    {
        $template = Template::create(['title' => 'Ingreso de muestra', 'type' => 'sample_entry']);
        ReceptionTemplate::create([
            'template_id' => $template->id,
            'internal_sample_code' => 'M-ARB-1',
            'client' => 'Pesquera del Sur SpA',
            'delivered_by' => 'Juana Pérez',
            'sample_identifier' => 'Muelle norte punto 4',
            'matrix' => 'Agua de mar',
        ]);
        $entry = SampleEntry::create(['template_id' => $template->id, 'internal_sample_code' => 'M-ARB-1']);
        $bioassay = $this->scenario(['sample_entry_id' => $entry->id]);

        $content = $this->download($this->userWithRole('Supervisor'), $bioassay)->streamedContent();

        $this->assertStringContainsString(';M-ARB-1;', $content);
        foreach (['Pesquera del Sur', 'Juana Pérez', 'Muelle norte', 'Agua de mar', 'foto.jpg'] as $text) {
            $this->assertStringNotContainsString($text, $content);
        }
    }

    // ===== Sin fotos vigentes =====

    public function test_bioassay_without_current_photos_has_no_button_and_only_the_header()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();

        // Una fallida y una anulada: ninguna vigente
        $this->apiDown = true;
        $this->upload($analist, $bioassay, '1', 1);
        $this->apiDown = false;
        $v = $this->upload($analist, $bioassay, '1', 2);
        $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $v), ['reason' => 'Réplica equivocada'])->assertOk();

        $supervisor = $this->userWithRole('Supervisor');
        $this->page($supervisor, $bioassay)
            ->assertSee('Indicadores IA')
            ->assertDontSee('Descargar CSV');

        $this->assertSame([self::HEADER], $this->lines($this->download($supervisor, $bioassay)));
    }
}
