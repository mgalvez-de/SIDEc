<?php

namespace Tests\Feature;

use App\Models\ArbaciaLarvalStage;
use App\Models\Equipment;
use App\Models\ImageAnalysis;
use App\Services\ArbaciaAnalysisSummary;
use App\Services\ArbaciaReplicaCounts;
use App\Support\NumberFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Indicadores del análisis de imágenes por ensayo (modal «Indicadores IA» de la planilla) y umbral
 * por clase en el detalle de la foto.
 * La API se simula con Http::fake() y los fixtures de resources/fixtures/larvas_api.
 * predict_mixed: detecciones 1–12 y 29 pluteus (13), 13–28 otro (16), total 29; candidatas 30 pluteus,
 * 31 otro y 32 pluteus; inference_time_ms 412,7; modelo larvas_v1_yolo11n_seg_640.onnx (7e04090e…).
 *
 * Escenario (scenario()):
 *   A (fila 3, réplica 2): revisión con 5 decisiones (reclasificar 13, descartar 1 y 2, aceptar la
 *     candidata 30, agregar un pluteus) → 14 / 29.
 *   B (fila 3, réplica 2): revisión sin cambios → 13 / 29.
 *   C (fila 3, réplica 3): una revisión que reclasifica y otra, vigente, que descarta 1 → 12 / 28.
 *   D (control, réplica 1): falló (503).
 *   E (control, réplica 1): revisada (descarta 3) y después anulada: ni ella ni su revisión cuentan.
 *   F (fila 5, réplica 1): falló (503) y se reemplazó por G, vigente y sin revisar → 13 / 29.
 */
class ArbaciaAnalysisSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private $microscope;
    private $camera;
    private $photos = 0;
    private static $jpeg;

    /** @var bool la API simulada responde 503 */
    private $apiDown = false;

    /** @var array claves que la API simulada agrega a params */
    private $extraParams = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['larvas_api.url' => 'http://larvas.test', 'larvas_api.key' => 'clave-de-prueba']);

        $this->microscope = Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-01', 'name' => 'Microscopio']);
        $this->camera = Equipment::create(['type' => 'camera', 'code' => 'EQ-CAM-01', 'name' => 'Cámara']);

        // Responde predict_mixed con el hash de la foto que llega (o 503 si $apiDown)
        Http::fake(function ($request) {
            if ($this->apiDown) {
                return Http::response($this->fixtureRaw('error_503'), 503);
            }
            $contents = collect($request->data())->firstWhere('name', 'file')['contents'];
            $data = json_decode($this->fixtureRaw('predict_mixed'), true);
            $data['params'] = $this->extraParams + $data['params'];
            $data['image_metadata']['image_sha256'] = hash('sha256', is_resource($contents) ? stream_get_contents($contents, -1, 0) : (string) $contents);

            return Http::response(json_encode($data), 200);
        });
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

    private function larval(string $sample = 'M-ARB-1'): ArbaciaLarvalStage
    {
        return ArbaciaLarvalStage::create(['sample' => $sample, 'matrix' => 'Agua de mar']);
    }

    private function upload($user, $bioassay, string $rowKey, int $replica)
    {
        return $this->actingAs($user)
            ->post(route('arbacia-larval-stage.analyses.store', $bioassay), $this->fields($rowKey, $replica) + ['image' => $this->photo()], self::JSON)
            ->assertCreated();
    }

    private function review($user, ImageAnalysis $analysis, array $items, ?string $reason = 'Revisión al microscopio')
    {
        return $this->actingAs($user)->postJson(
            route('arbacia-larval-stage.analyses.review', $analysis),
            array_filter(['reason' => $reason, 'items' => $items], fn ($value) => $value !== null)
        )->assertCreated();
    }

    private function last(): ImageAnalysis
    {
        return ImageAnalysis::latest('id')->first();
    }

    // Una foto fallida (F) reemplazada por una vigente sin revisar (G), en la fila 5, réplica 1
    private function failedAndReplaced($user, ArbaciaLarvalStage $bioassay): void
    {
        $this->apiDown = true;
        $this->upload($user, $bioassay, '5', 1);
        $this->apiDown = false;
        $this->actingAs($user)->post(route('arbacia-larval-stage.analyses.supersede', $this->last()),
            $this->fields('5', 1) + ['image' => $this->photo(), 'reason' => 'El servicio no respondía'], self::JSON)->assertCreated();
    }

    // Arma el escenario descrito arriba y devuelve el bioensayo
    private function scenario(): ArbaciaLarvalStage
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();

        $this->failedAndReplaced($analist, $bioassay);

        $this->upload($analist, $bioassay, '3', 2);
        $this->review($analist, $this->last(), [
            ['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus'],
            ['action' => 'discard', 'instance_id' => 1],
            ['action' => 'discard', 'instance_id' => 2],
            ['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'pluteus'],
            ['action' => 'add', 'to_label' => 'pluteus', 'x' => 1, 'y' => 1],
        ]);

        $this->upload($analist, $bioassay, '3', 2);
        $this->review($analist, $this->last(), [], null);

        $this->upload($analist, $bioassay, '3', 3);
        $c = $this->last();
        $this->review($analist, $c, [['action' => 'reclassify', 'instance_id' => 14, 'to_label' => 'pluteus']]);
        $this->review($analist, $c, [['action' => 'discard', 'instance_id' => 1]]);

        $this->apiDown = true;
        $this->upload($analist, $bioassay, 'control', 1);
        $this->apiDown = false;

        $this->upload($analist, $bioassay, 'control', 1);
        $e = $this->last();
        $this->review($analist, $e, [['action' => 'discard', 'instance_id' => 3]]);
        $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $e), ['reason' => 'Réplica equivocada'])->assertOk();

        return $bioassay;
    }

    // Ida y vuelta media y máxima de los análisis con resultado de un bioensayo (la mide el cliente HTTP)
    private function roundTrip(ArbaciaLarvalStage $bioassay): array
    {
        $values = ImageAnalysis::forBioassay($bioassay)->whereNotNull('summary')->pluck('round_trip_ms')->map(fn ($ms) => (float) $ms);

        return ['avg' => round($values->avg(), 1), 'max' => round($values->max(), 1)];
    }

    private function page($user, ArbaciaLarvalStage $bioassay)
    {
        return $this->actingAs($user)->get(route('arbacia-larval-stage.edit', $bioassay))->assertOk();
    }

    // ===== Cifras del bioensayo =====

    public function test_bioassay_figures()
    {
        $bioassay = $this->scenario();

        $this->assertSame([
            'registered' => 7, 'photos' => 4, 'failed' => 1, 'voided' => 1, 'replaced' => 1, 'failed_attempts' => 2,
            'top_failure' => ['code' => 'api_model_not_loaded', 'text' => 'El modelo de análisis no está cargado en el servicio.', 'count' => 2],
            'reviewed' => 3, 'reviewed_with_changes' => 2, 'reviewed_without_changes' => 1, 'unreviewed' => 1,
            'reviewed_percent' => 75.0,
            'decisions' => ['reclassify' => 1, 'discard' => 3, 'add' => 1, 'accept_candidate' => 1],
            // Calculado a mano: fotos vigentes revisadas A, B y C, con 29 detecciones de la IA cada una = 87.
            // Decisiones sobre detecciones de sus revisiones vigentes: A reclasifica 1 y descarta 2; C (vigente)
            // descarta 1. Corregidas = 4 → 4 / 87 = 4,5977 % ≈ 4,60 %; reclasificar 1 / 87 = 1,15 %;
            // descartar 3 / 87 = 3,45 %. Agregar (1) y aceptar candidata (1) van aparte.
            'reviewed_detections' => 87, 'corrected' => 4, 'corrected_percent' => 4.6,
            'by_type' => ['reclassify' => ['count' => 1, 'percent' => 1.15], 'discard' => ['count' => 3, 'percent' => 3.45]],
            'linked' => true, 'larva_label' => 'Pluteus',
            'larva' => 14 + 13 + 12 + 13, 'total' => 29 + 29 + 28 + 29, 'percent' => 45.22, // 52 / 115
            // Tiempos: los 5 análisis con resultado (A, B, C, E y G)
            'inference_ms' => ['avg' => 412.7, 'max' => 412.7],
            'round_trip_ms' => $this->roundTrip($bioassay),
            'models' => [['file' => 'larvas_v1_yolo11n_seg_640.onnx', 'sha' => '7e04090e', 'photos' => 4]],
        ], app(ArbaciaAnalysisSummary::class)->forBioassay($bioassay));
    }

    public function test_bioassay_figures_use_the_same_counts_as_the_sheet()
    {
        $bioassay = $this->scenario();

        $summary = app(ArbaciaAnalysisSummary::class)->forBioassay($bioassay);
        $replicas = app(ArbaciaReplicaCounts::class)->totals($bioassay);

        foreach (['photos', 'reviewed', 'larva', 'total'] as $field) {
            $this->assertSame(array_sum(array_column($replicas, $field)), $summary[$field], $field);
        }
    }

    public function test_figures_of_a_bioassay_do_not_include_another_bioassay()
    {
        $bioassay = $this->scenario();
        $before = app(ArbaciaAnalysisSummary::class)->forBioassay($bioassay);

        // Otro bioensayo: una foto revisada con un descarte y una fallida
        $analist = $this->userWithRole('Analist');
        $other = $this->larval('M-ARB-2');
        $this->upload($analist, $other, '1', 1);
        $this->review($analist, $this->last(), [['action' => 'discard', 'instance_id' => 5]]);
        $this->apiDown = true;
        $this->upload($analist, $other, '1', 2);
        $this->apiDown = false;

        $after = app(ArbaciaAnalysisSummary::class)->forBioassay($bioassay);
        $this->assertSame($before, $after);

        $figures = app(ArbaciaAnalysisSummary::class)->forBioassay($other);
        $this->assertSame([2, 1, 1, 1, 1, 29, 1, 3.45, 12, 28], [
            $figures['registered'], $figures['photos'], $figures['failed_attempts'], $figures['reviewed'],
            $figures['decisions']['discard'], $figures['reviewed_detections'], $figures['corrected'], $figures['corrected_percent'],
            $figures['larva'], $figures['total'],
        ]);
    }

    // ===== Botón y modal en la planilla =====

    public function test_sheet_shows_the_button_and_the_modal_with_every_figure()
    {
        $bioassay = $this->scenario();
        $roundTrip = $this->roundTrip($bioassay);

        $this->page($this->userWithRole('Supervisor'), $bioassay)
            ->assertSee('data-bs-target="#analysisIndicatorsModal"', false)
            ->assertSee('Indicadores IA')
            ->assertSee('id="analysisIndicatorsModal"', false)
            ->assertSee('Indicadores del análisis con IA de este ensayo')
            ->assertSee(json_encode(route('arbacia-larval-stage.analyses.state', $bioassay)), false)
            // Conteo
            ->assertSee('45,22 %')
            ->assertSee('% de Pluteus · Larva/Total: 52 / 115')
            ->assertSee('4 fotos vigentes')
            // Revisión
            ->assertSee('75,00 %')
            ->assertSee('3 de 4 fotos vigentes revisadas (2 con cambios, 1 sin cambios)')
            ->assertSee('1 sin revisar')
            // Correcciones (4 / 87 = 4,60 %)
            ->assertSee('4,60 %')
            ->assertSee('4 de 87 detecciones de las fotos revisadas')
            ->assertSeeInOrder(['Reclasificar: 1 (1,15 %)', 'Descartar: 3 (3,45 %)'])
            ->assertSee('Aparte, no son detecciones de la IA: Agregar: 1 · Aceptar candidata: 1')
            // Fallos
            ->assertSee('análisis fallidos (1 ya reemplazado o anulado)')
            ->assertSee('Causa más frecuente: El modelo de análisis no está cargado en el servicio.')
            ->assertSee('1 foto anulada · 1 foto reemplazada')
            // Tiempos
            ->assertSee('412,7 ms')
            ->assertSee('Inferencia máxima: 412,7 ms')
            ->assertSee('Ida y vuelta: media ' . NumberFormat::format($roundTrip['avg'], 1) . ' ms · máxima ' . NumberFormat::format($roundTrip['max'], 1) . ' ms')
            // Modelo
            ->assertSee('larvas_v1_yolo11n_seg_640.onnx')
            ->assertSee('huella <code>7e04090e</code>', false);
    }

    public function test_sheet_without_analyses_says_so_in_the_modal()
    {
        $this->page($this->userWithRole('Supervisor'), $this->larval())
            ->assertSee('Indicadores IA')
            ->assertSee('Aún no hay análisis en este bioensayo.');
    }

    public function test_singular_and_plural()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $this->failedAndReplaced($analist, $bioassay);

        $this->page($analist, $bioassay)
            ->assertSee('1 foto vigente')
            ->assertSee('0 de 1 foto vigente revisada (0 con cambios, 0 sin cambios)')
            ->assertSee('0 de 0 detecciones de las fotos revisadas')
            ->assertSee('análisis fallido (1 ya reemplazado o anulado)')
            ->assertDontSee('análisis fallidos')
            ->assertSee('0 fotos anuladas · 1 foto reemplazada');

        // Con más de uno, en plural
        $this->apiDown = true;
        $this->upload($analist, $bioassay, '5', 2);
        $this->upload($analist, $bioassay, '5', 2);
        $this->apiDown = false;
        $this->page($analist, $bioassay)
            ->assertSee('análisis fallidos (1 ya reemplazado o anulado)');
    }

    public function test_a_validated_bioassay_still_shows_its_figures()
    {
        $bioassay = $this->scenario();
        $bioassay->forceFill(['validated_at' => now()])->save();

        $this->page($this->userWithRole('Analist'), $bioassay)
            ->assertSee('Indicadores IA')
            ->assertSee('% de Pluteus · Larva/Total: 52 / 115');
    }

    public function test_only_state_brings_the_figures()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();

        // Subir, revisar y anular ya no traen assay_summary
        $this->assertArrayNotHasKey('assay_summary', $this->upload($analist, $bioassay, '3', 2)->json());
        $analysis = $this->last();
        $this->assertArrayNotHasKey('assay_summary', $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->json());

        // El estado sí, al día con la revisión
        $state = $this->actingAs($analist)->getJson(route('arbacia-larval-stage.analyses.state', $bioassay))->assertOk();
        $this->assertStringContainsString('1 de 1 foto vigente revisada (1 con cambios, 0 sin cambios)', $state->json('assay_summary'));

        $void = $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $analysis), ['reason' => 'Réplica equivocada'])->assertOk();
        $this->assertArrayNotHasKey('assay_summary', $void->json());
        $state = $this->actingAs($analist)->getJson(route('arbacia-larval-stage.analyses.state', $bioassay))->assertOk();
        $this->assertStringContainsString('1 foto anulada', $state->json('assay_summary'));
    }

    public function test_the_dashboard_does_not_show_the_figures()
    {
        $this->scenario();

        $this->actingAs($this->userWithRole('Area Manager'))->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Análisis de imágenes con IA')
            ->assertDontSee('Indicadores IA');
    }

    // ===== Detalle: umbral por clase =====

    public function test_detail_shows_the_class_thresholds_when_the_response_has_them()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();

        // Respuesta con umbral por clase en params (API 0.6.0)
        $this->extraParams = ['class_conf_thresholds' => ['pluteus' => 0.8, 'otro' => 0.6]];
        $this->upload($analist, $bioassay, '3', 2);
        $analysis = $this->last();

        $this->assertSame(['pluteus' => 0.8, 'otro' => 0.6], $analysis->classConfThresholds());
        $this->actingAs($analist)->get(route('arbacia-larval-stage.analyses.show', $analysis))
            ->assertOk()
            ->assertSee('conf por clase: Pluteus 0,80, Otros estadios 0,60 · iou')
            ->assertDontSee('conf ' . \App\Support\NumberFormat::format($analysis->conf, 2) . ' · iou');
    }

    public function test_detail_without_class_thresholds_keeps_the_single_conf()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $this->upload($analist, $bioassay, '3', 2);
        $analysis = $this->last();

        $this->assertSame([], $analysis->classConfThresholds());
        $this->actingAs($analist)->get(route('arbacia-larval-stage.analyses.show', $analysis))
            ->assertOk()
            ->assertSee('conf ' . \App\Support\NumberFormat::format($analysis->conf, 2) . ' · iou')
            ->assertDontSee('conf por clase');
    }
}
