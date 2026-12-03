<?php

namespace Tests\Feature;

use App\Models\AnalysisReview;
use App\Models\AnalysisReviewItem;
use App\Models\ArbaciaLarvalStage;
use App\Models\Equipment;
use App\Models\ImageAnalysis;
use App\Services\ArbaciaReplicaCounts;
use App\Services\LarvasApi\LarvasApiException;
use App\Services\LarvasApi\PredictResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

/**
 * Candidatas de API_larvas y revisión del operador sobre el resultado de la IA.
 * La API se simula con Http::fake() y los fixtures de resources/fixtures/larvas_api.
 * predict_mixed: detecciones 1–12 y 29 pluteus (13), 13–28 otro (16), total 29;
 * candidatas 30 pluteus, 31 otro y 32 pluteus. La foto de prueba mide 640 × 512 px.
 */
class ArbaciaAnalysisReviewTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private $microscope;
    private $camera;
    private $photos = 0;
    private static $jpeg;

    /** @var string fixture con que responde la API simulada */
    private $fixture = 'predict_mixed';

    /** @var bool la API simulada responde 503 */
    private $apiDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['larvas_api.url' => 'http://larvas.test', 'larvas_api.key' => 'clave-de-prueba']);

        $this->microscope = Equipment::create(['type' => 'microscope', 'code' => 'EQ-MIC-01', 'name' => 'Microscopio']);
        $this->camera = Equipment::create(['type' => 'camera', 'code' => 'EQ-CAM-01', 'name' => 'Cámara']);

        // Responde el fixture de turno con el hash de la foto que llega (o 503 si $apiDown)
        Http::fake(function ($request) {
            if ($this->apiDown) {
                return Http::response($this->fixtureRaw('error_503'), 503);
            }
            $contents = collect($request->data())->firstWhere('name', 'file')['contents'];
            $data = $this->fixture($this->fixture);
            $data['image_metadata']['image_sha256'] = hash('sha256', is_resource($contents) ? stream_get_contents($contents, -1, 0) : (string) $contents);

            return Http::response(json_encode($data), 200);
        });
    }

    // ===== Ayudas =====

    private function larval(): ArbaciaLarvalStage
    {
        return ArbaciaLarvalStage::create(['sample' => 'M-ARB-1', 'matrix' => 'Agua de mar']);
    }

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

    private function fixture(string $name): array
    {
        return json_decode($this->fixtureRaw($name), true);
    }

    private function fields(string $rowKey = '3', int $replica = 2): array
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

    private function upload($user, $bioassay, string $rowKey = '3', int $replica = 2): ImageAnalysis
    {
        $this->actingAs($user)
            ->post(route('arbacia-larval-stage.analyses.store', $bioassay), $this->fields($rowKey, $replica) + ['image' => $this->photo()], self::JSON)
            ->assertCreated();

        return ImageAnalysis::latest('id')->first();
    }

    private function review($user, ImageAnalysis $analysis, array $items, ?string $reason = 'Revisión al microscopio')
    {
        return $this->actingAs($user)->postJson(
            route('arbacia-larval-stage.analyses.review', $analysis),
            array_filter(['reason' => $reason, 'items' => $items], fn ($value) => $value !== null)
        );
    }

    // ===== Candidatas =====

    public function test_candidates_are_requested_and_recorded_without_changing_the_ai_count()
    {
        $analysis = $this->upload($this->userWithRole('Analist'), $this->larval());

        $this->assertSame(ImageAnalysis::STATUS_COMPLETED, $analysis->status);
        $this->assertSame(0.5, $analysis->candidate_conf);
        $this->assertSame([30, 31, 32], array_column($analysis->candidates, 'instance_id'));
        $this->assertSame(['pluteus', 'otro', 'pluteus'], array_column($analysis->candidates, 'label'));
        $this->assertSame(29, $analysis->summary['total_instances']);
        $this->assertCount(29, $analysis->instances);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'candidates=true')
            && ! str_contains($request->url(), 'candidate_conf'));
    }

    public function test_a_response_without_candidates_is_accepted()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();

        // API anterior a 0.4.0: sin la clave candidates
        $this->fixture = 'predict_no_candidates';
        $old = $this->upload($analist, $bioassay);
        $this->assertSame([ImageAnalysis::STATUS_COMPLETED, null, null], [$old->status, $old->candidates, $old->candidate_conf]);
        $this->assertSame(2, $old->summary['total_instances']);

        // API 0.4.0 sin candidatas en la foto
        $this->fixture = 'predict_empty';
        $empty = $this->upload($analist, $bioassay);
        $this->assertSame([ImageAnalysis::STATUS_COMPLETED, [], 0.5], [$empty->status, $empty->candidates, $empty->candidate_conf]);
    }

    public function invalidCandidates(): array
    {
        return [
            'instance_id repetido con una detección' => [fn (array &$data) => $data['candidates'][0]['instance_id'] = 1, 'repetido'],
            'instance_id repetido entre candidatas' => [fn (array &$data) => $data['candidates'][1]['instance_id'] = 30, 'repetido'],
            'etiqueta desconocida' => [fn (array &$data) => $data['candidates'][0]['label'] = 'nauplio', 'nauplio'],
            'confianza sobre conf' => [fn (array &$data) => $data['candidates'][2]['confidence'] = 0.8001, 'supera'],
            'candidata incompleta' => [function (array &$data) {
                unset($data['candidates'][0]['bbox_xyxy']);
            }, 'bbox_xyxy'],
            'candidates no es lista' => [fn (array &$data) => $data['candidates'] = 'x', 'lista'],
        ];
    }

    /** @dataProvider invalidCandidates */
    public function test_predict_result_rejects_invalid_candidates(callable $break, string $detail)
    {
        $data = $this->fixture('predict_mixed');
        $break($data);

        try {
            PredictResult::fromBody(json_encode($data), $data['image_metadata']['image_sha256'], 10.0);
            $this->fail('Se esperaba contract_mismatch');
        } catch (LarvasApiException $e) {
            $this->assertSame('contract_mismatch', $e->errorCode);
            $this->assertStringContainsString($detail, $e->getMessage());
        }
    }

    public function test_predict_result_accepts_a_candidate_equal_to_conf_and_null_candidates()
    {
        $data = $this->fixture('predict_mixed');
        $data['candidates'][0]['confidence'] = 0.8;
        $this->assertCount(3, PredictResult::fromBody(json_encode($data), $data['image_metadata']['image_sha256'], 10.0)->toAttributes()['candidates']);

        $data['candidates'] = null;
        $data['params']['candidate_conf'] = null;
        $attributes = PredictResult::fromBody(json_encode($data), $data['image_metadata']['image_sha256'], 10.0)->toAttributes();
        $this->assertSame([null, null], [$attributes['candidates'], $attributes['candidate_conf']]);
    }

    // ===== Conteo revisado =====

    public function reviewCases(): array
    {
        return [
            'reclasificar otro → pluteus' => [[['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus']], 14, 29, ['pluteus' => 14, 'otro' => 15]],
            'reclasificar pluteus → otro' => [[['action' => 'reclassify', 'instance_id' => 29, 'to_label' => 'otro']], 12, 29, ['pluteus' => 12, 'otro' => 17]],
            'descartar un pluteus' => [[['action' => 'discard', 'instance_id' => 1]], 12, 28, ['pluteus' => 12, 'otro' => 16]],
            'descartar un otro' => [[['action' => 'discard', 'instance_id' => 20]], 13, 28, ['pluteus' => 13, 'otro' => 15]],
            'aceptar candidata como pluteus' => [[['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'pluteus']], 14, 30, ['pluteus' => 14, 'otro' => 16]],
            'aceptar candidata otro como pluteus' => [[['action' => 'accept_candidate', 'instance_id' => 31, 'to_label' => 'pluteus']], 14, 30, ['pluteus' => 14, 'otro' => 16]],
            'aceptar candidata como otro' => [[['action' => 'accept_candidate', 'instance_id' => 32, 'to_label' => 'otro']], 13, 30, ['pluteus' => 13, 'otro' => 17]],
            'agregar un pluteus' => [[['action' => 'add', 'to_label' => 'pluteus', 'x' => 100.5, 'y' => 200.25]], 14, 30, ['pluteus' => 14, 'otro' => 16]],
            'agregar un otro en el borde' => [[['action' => 'add', 'to_label' => 'otro', 'x' => 0, 'y' => 511.9]], 13, 30, ['pluteus' => 13, 'otro' => 17]],
            'combinadas' => [[
                ['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus'],
                ['action' => 'discard', 'instance_id' => 1],
                ['action' => 'discard', 'instance_id' => 2],
                ['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'pluteus'],
                ['action' => 'accept_candidate', 'instance_id' => 31, 'to_label' => 'otro'],
                ['action' => 'add', 'to_label' => 'pluteus', 'x' => 639, 'y' => 0],
            ], 14, 30, ['pluteus' => 14, 'otro' => 16]],
        ];
    }

    /** @dataProvider reviewCases */
    public function test_each_action_gives_the_reviewed_count(array $items, int $larva, int $total, array $counts)
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);

        $response = $this->review($analist, $analysis, $items)->assertCreated();

        $review = AnalysisReview::sole();
        $this->assertSame([$larva, $total, $counts, count($items)], [$review->larva, $review->total, $review->counts_by_class, $review->decision_count]);
        $this->assertSame([$analysis->id, $analist->id, 'Revisión al microscopio', null],
            [(int) $review->image_analysis_id, (int) $review->reviewed_by, $review->reason, $review->replaces_review_id]);
        $this->assertCount(count($items), $review->items);

        $response->assertJson([
            'review' => [
                'id' => $review->id, 'reviewer' => $analist->name, 'reason' => 'Revisión al microscopio', 'changes' => count($items),
                'ai' => ['larva' => 13, 'total' => 29, 'counts_by_class' => ['pluteus' => 13, 'otro' => 16]],
                'reviewed' => ['larva' => $larva, 'total' => $total, 'counts_by_class' => $counts],
            ],
            'analysis' => ['uuid' => $analysis->uuid, 'larva' => $larva, 'total' => $total, 'ai' => ['larva' => 13, 'total' => 29]],
            'replica' => ['row_key' => '3', 'replica' => 2, 'larva' => $larva, 'total' => $total, 'photos' => 1, 'reviewed' => 1],
        ])->assertJsonCount(1, 'photos');

        // La planilla recibe el conteo revisado; el resultado de la IA no cambia
        $row = $bioassay->fresh()->rows_data['3'];
        $this->assertSame([$larva, $total, round($larva / $total * 100, 2)], [$row['r2_larva'], $row['r2_total'], $row['r2_percent']]);
        $this->assertSame(29, $analysis->fresh()->summary['total_instances']);
        $this->assertCount(29, $analysis->fresh()->instances);
    }

    public function test_items_keep_the_ai_label_and_the_point()
    {
        $analist = $this->userWithRole('Analist');
        $analysis = $this->upload($analist, $this->larval());

        $this->review($analist, $analysis, [
            ['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus'],
            ['action' => 'discard', 'instance_id' => 1],
            ['action' => 'accept_candidate', 'instance_id' => 31, 'to_label' => 'pluteus'],
            ['action' => 'add', 'to_label' => 'otro', 'x' => 120.456, 'y' => 80],
        ])->assertCreated()->assertJsonPath('review.items.3', ['action' => 'add', 'instance_id' => null, 'from_label' => null, 'to_label' => 'otro', 'x' => 120.46, 'y' => 80]);

        $items = AnalysisReview::sole()->items->map(fn ($item) => $item->only(['action', 'instance_id', 'from_label', 'to_label', 'x', 'y']))->all();
        $this->assertSame([
            ['action' => 'reclassify', 'instance_id' => 13, 'from_label' => 'otro', 'to_label' => 'pluteus', 'x' => null, 'y' => null],
            ['action' => 'discard', 'instance_id' => 1, 'from_label' => 'pluteus', 'to_label' => null, 'x' => null, 'y' => null],
            ['action' => 'accept_candidate', 'instance_id' => 31, 'from_label' => 'otro', 'to_label' => 'pluteus', 'x' => null, 'y' => null],
            ['action' => 'add', 'instance_id' => null, 'from_label' => null, 'to_label' => 'otro', 'x' => 120.46, 'y' => 80.0],
        ], $items);
    }

    public function test_the_display_name_does_not_change_what_is_sent_or_stored()
    {
        $analist = $this->userWithRole('Analist');
        $analysis = $this->upload($analist, $this->larval());

        $this->review($analist, $analysis, [
            ['action' => 'reclassify', 'instance_id' => 29, 'to_label' => 'otro'],
            ['action' => 'accept_candidate', 'instance_id' => 32, 'to_label' => 'otro'],
            ['action' => 'add', 'to_label' => 'otro', 'x' => 100.5, 'y' => 200.25],
        ])->assertCreated();

        $review = AnalysisReview::sole();
        $this->assertSame(['otro', 'otro', 'otro'], $review->items->pluck('to_label')->all());
        $this->assertSame(['pluteus' => 12, 'otro' => 19], $review->counts_by_class);

        // El nombre que se muestra no es una clase del modelo: se rechaza como cualquier otra clase desconocida
        $this->review($analist, $analysis, [['action' => 'add', 'to_label' => 'Otros estadios', 'x' => 200, 'y' => 200]])
            ->assertStatus(422);
        $this->assertSame(1, AnalysisReview::count());

        // El detalle muestra «Otros estadios» y entrega al JavaScript la clase interna
        $data = $this->pageData($this->showPage($analist, $analysis)->assertSee('Otros estadios'));
        $this->assertSame(['otro', 'otro', 'otro'], array_column($data['items'], 'to_label'));
    }

    public function invalidReviews(): array
    {
        return [
            'detección inexistente' => [[['action' => 'reclassify', 'instance_id' => 99, 'to_label' => 'pluteus']], 'items.0.instance_id', 'La detección 99 no existe en esta foto.'],
            'descartar una candidata' => [[['action' => 'discard', 'instance_id' => 30]], 'items.0.instance_id', 'La detección 30 no existe en esta foto.'],
            'candidata inexistente' => [[['action' => 'accept_candidate', 'instance_id' => 1, 'to_label' => 'pluteus']], 'items.0.instance_id', 'La candidata 1 no existe en esta foto.'],
            'dos decisiones sobre una detección' => [[
                ['action' => 'reclassify', 'instance_id' => 5, 'to_label' => 'otro'],
                ['action' => 'discard', 'instance_id' => 5],
            ], 'items.1.instance_id', 'La detección 5 tiene más de una decisión.'],
            'dos decisiones sobre una candidata' => [[
                ['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'otro'],
                ['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'pluteus'],
            ], 'items.1.instance_id', 'La candidata 30 tiene más de una decisión.'],
            'reclasificar a la misma clase' => [[['action' => 'reclassify', 'instance_id' => 1, 'to_label' => 'pluteus']], 'items.0.to_label', 'La detección 1 ya es de la clase "pluteus".'],
            'clase fuera del modelo' => [[['action' => 'add', 'to_label' => 'nauplio', 'x' => 1, 'y' => 1]], 'items.0.to_label', 'La clase "nauplio" no es una clase del modelo de esta foto (pluteus, otro).'],
            'clase fuera del modelo al aceptar' => [[['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'nauplio']], 'items.0.to_label', 'La clase "nauplio" no es una clase del modelo de esta foto (pluteus, otro).'],
            'punto fuera a la derecha' => [[['action' => 'add', 'to_label' => 'pluteus', 'x' => 640, 'y' => 10]], 'items.0.x', 'El punto (640, 10) queda fuera de la imagen (640 × 512 px).'],
            'punto negativo' => [[['action' => 'add', 'to_label' => 'pluteus', 'x' => 10, 'y' => -1]], 'items.0.x', 'El punto (10, -1) queda fuera de la imagen (640 × 512 px).'],
            'punto fuera abajo' => [[['action' => 'add', 'to_label' => 'pluteus', 'x' => 10, 'y' => 512]], 'items.0.x', 'El punto (10, 512) queda fuera de la imagen (640 × 512 px).'],
            'agregar sin punto' => [[['action' => 'add', 'to_label' => 'pluteus']], 'items.0.x', 'Un individuo agregado necesita su punto (x, y).'],
            'agregar con instance_id' => [[['action' => 'add', 'instance_id' => 3, 'to_label' => 'pluteus', 'x' => 1, 'y' => 1]], 'items.0.instance_id', 'Un individuo agregado no lleva instance_id: se indica con su punto (x, y).'],
            'punto en una reclasificación' => [[['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus', 'x' => 1, 'y' => 1]], 'items.0.x', 'Solo un individuo agregado lleva un punto (x, y).'],
            'descartar con clase' => [[['action' => 'discard', 'instance_id' => 1, 'to_label' => 'otro']], 'items.0.to_label', 'Descartar la detección 1 no lleva clase.'],
            'reclasificar sin clase' => [[['action' => 'reclassify', 'instance_id' => 1]], 'items.0.to_label', 'Falta la clase decidida (to_label).'],
            'acción desconocida' => [[['action' => 'borrar', 'instance_id' => 1]], 'items.0.action', 'acción no es una opción válida.'],
        ];
    }

    /** @dataProvider invalidReviews */
    public function test_invalid_decisions_answer_422_and_record_nothing(array $items, string $field, string $message)
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);
        $sheet = $bioassay->fresh()->rows_data;

        $this->review($analist, $analysis, $items)
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field => $message]);

        $this->assertSame(0, AnalysisReview::count());
        $this->assertSame(0, AnalysisReviewItem::count());
        $this->assertSame($sheet, $bioassay->fresh()->rows_data);
    }

    public function test_reason_is_required_when_there_are_decisions()
    {
        $analist = $this->userWithRole('Analist');
        $analysis = $this->upload($analist, $this->larval());
        $discard = [['action' => 'discard', 'instance_id' => 1]];

        $this->review($analist, $analysis, $discard, null)
            ->assertStatus(422)->assertJsonValidationErrors(['reason' => 'El motivo es obligatorio cuando la revisión tiene decisiones.']);
        $this->review($analist, $analysis, $discard, 'Ok')->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($analist)->postJson(route('arbacia-larval-stage.analyses.review', $analysis), ['reason' => 'Sin lista'])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(0, AnalysisReview::count());
    }

    public function test_a_review_without_changes_is_recorded_with_the_ai_count()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);

        $this->review($analist, $analysis, [], null)
            ->assertCreated()
            ->assertJsonPath('message', 'Revisión sin cambios registrada: Fila 3, réplica 2, foto 1. Conteo revisado: 13 / 29 (IA: 13 / 29).')
            ->assertJsonPath('replica.reviewed', 1);

        $review = AnalysisReview::sole();
        $this->assertSame([0, 13, 29, null], [$review->decision_count, $review->larva, $review->total, $review->reason]);
        $this->assertSame(['pluteus' => 13, 'otro' => 16], $review->counts_by_class);
        $this->assertSame(0, AnalysisReviewItem::count());
        $this->assertSame([13, 29], [$bioassay->fresh()->rows_data['3']['r2_larva'], $bioassay->fresh()->rows_data['3']['r2_total']]);
    }

    public function test_a_new_review_replaces_the_previous_one_and_both_are_kept()
    {
        $analist = $this->userWithRole('Analist');
        $supervisor = $this->userWithRole('Supervisor');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);

        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $first = AnalysisReview::sole();

        // La segunda revisión trae su conjunto completo de decisiones (ya no descarta la 1)
        $this->review($supervisor, $analysis, [['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus']], 'Segunda revisión')
            ->assertCreated()
            ->assertJsonPath('review.replaces_review_id', $first->id)
            ->assertJsonPath('analysis.review.reviewer', $supervisor->name)
            ->assertJsonPath('replica.larva', 14)
            ->assertJsonPath('replica.total', 29);

        $this->assertSame(2, AnalysisReview::count());
        $second = AnalysisReview::latest('id')->first();
        $this->assertSame([$first->id, 14, 29], [(int) $second->replaces_review_id, $second->larva, $second->total]);
        $this->assertSame([12, 28], [$first->fresh()->larva, $first->fresh()->total]);
        $this->assertSame($second->id, $analysis->fresh()->currentReview->id);
        $this->assertSame(['reclassify'], $second->items->pluck('action')->all());
        $this->assertSame([14, 29], [$bioassay->fresh()->rows_data['3']['r2_larva'], $bioassay->fresh()->rows_data['3']['r2_total']]);

        // Una tercera revisión sin cambios vuelve al conteo de la IA
        $this->review($analist, $analysis, [], null)->assertCreated();
        $this->assertSame((int) $second->id, (int) AnalysisReview::latest('id')->first()->replaces_review_id);
        $this->assertSame([13, 29], [$bioassay->fresh()->rows_data['3']['r2_larva'], $bioassay->fresh()->rows_data['3']['r2_total']]);
    }

    public function test_the_sheet_uses_the_reviewed_count_in_percent_average_and_inhibition()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $control = $this->upload($analist, $bioassay, 'control', 1);
        $this->upload($analist, $bioassay, '3', 1);

        // Control: 13 + 2 candidatas aceptadas = 15 / 31 = 48,39 %. Fila 3 sin revisión: 13 / 29 = 44,83 %.
        $this->review($analist, $control, [
            ['action' => 'accept_candidate', 'instance_id' => 30, 'to_label' => 'pluteus'],
            ['action' => 'accept_candidate', 'instance_id' => 32, 'to_label' => 'pluteus'],
        ])->assertCreated();

        $bioassay->refresh();
        $this->assertSame([15, 31, 48.39, 48.39, 48.39], [
            $bioassay->control_data['r1_larva'], $bioassay->control_data['r1_total'], $bioassay->control_data['r1_percent'],
            $bioassay->control_data['larval_pluteus_avg'], $bioassay->control_data['total_larva_percent'],
        ]);
        $this->assertSame([13, 29, 44.83, 44.83, 7.36], [
            $bioassay->rows_data['3']['r1_larva'], $bioassay->rows_data['3']['r1_total'], $bioassay->rows_data['3']['r1_percent'],
            $bioassay->rows_data['3']['larval_pluteus_percent'], $bioassay->rows_data['3']['inhibition_percent'],
        ]);
    }

    public function test_the_target_and_complete_use_the_reviewed_total()
    {
        config(['larvas_api.replica_target' => 30]);
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);

        $this->review($analist, $analysis, [['action' => 'add', 'to_label' => 'pluteus', 'x' => 5, 'y' => 5]])
            ->assertCreated()
            ->assertJson(['replica' => ['total' => 30, 'target' => 30, 'complete' => true]]);

        $this->actingAs($analist)
            ->post(route('arbacia-larval-stage.analyses.store', $bioassay), $this->fields() + ['image' => $this->photo()], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('replica');

        // Al descartar en una revisión nueva, la réplica vuelve a aceptar fotos
        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])
            ->assertJson(['replica' => ['total' => 28, 'complete' => false]]);
    }

    public function test_voiding_or_replacing_a_reviewed_photo_takes_its_review_out_of_the_sum()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $first = $this->upload($analist, $bioassay);
        $second = $this->upload($analist, $bioassay);
        $this->review($analist, $first, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $this->review($analist, $second, [['action' => 'add', 'to_label' => 'pluteus', 'x' => 1, 'y' => 1]])
            ->assertJson(['replica' => ['larva' => 12 + 14, 'total' => 28 + 30, 'photos' => 2, 'reviewed' => 2]]);

        // Anular la primera: solo queda la segunda, revisada
        $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $first), ['reason' => 'Réplica equivocada'])
            ->assertOk()
            ->assertJson(['replica' => ['larva' => 14, 'total' => 30, 'photos' => 1, 'reviewed' => 1]]);

        // Reemplazar la segunda: la nueva aporta el conteo de la IA y no hereda la revisión
        $response = $this->actingAs($analist)->post(route('arbacia-larval-stage.analyses.supersede', $second),
            $this->fields() + ['image' => $this->photo(), 'reason' => 'Foto desenfocada'], self::JSON)->assertCreated();
        $new = ImageAnalysis::latest('id')->first();
        $this->assertNull($new->currentReview);
        $response->assertJson([
            'analysis' => ['uuid' => $new->uuid, 'larva' => 13, 'total' => 29, 'review' => null],
            'replica' => ['larva' => 13, 'total' => 29, 'photos' => 1, 'reviewed' => 0],
        ]);
        $this->assertSame([13, 29], [$bioassay->fresh()->rows_data['3']['r2_larva'], $bioassay->fresh()->rows_data['3']['r2_total']]);

        // Las revisiones de las fotos que salieron se conservan
        $this->assertSame(2, AnalysisReview::count());
    }

    // ===== Permisos y estado de la foto =====

    public function test_validated_bioassay_answers_403()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);
        $bioassay->update(['validated_by' => $this->userWithRole('Manager')->id, 'validated_at' => now()]);

        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->assertForbidden();
        $this->review($analist, $analysis, [], null)->assertForbidden();
        $this->assertSame(0, AnalysisReview::count());
    }

    public function test_replica_totals_do_not_query_once_per_photo()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $counts = app(ArbaciaReplicaCounts::class);
        $queries = function () use ($counts, $bioassay) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $counts->totals($bioassay);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->review($analist, $this->upload($analist, $bioassay, 'control', 1), [], null)->assertCreated();
        $withOne = $queries();

        foreach ([['3', 1], ['4', 2]] as [$row, $replica]) {
            $this->review($analist, $this->upload($analist, $bioassay, $row, $replica), [], null)->assertCreated();
        }
        $this->upload($analist, $bioassay, '5', 1);

        $this->assertSame($withOne, $queries());
    }

    public function test_only_current_completed_photos_can_be_reviewed()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $replaced = $this->upload($analist, $bioassay);
        $voided = $this->upload($analist, $bioassay);
        $this->actingAs($analist)->post(route('arbacia-larval-stage.analyses.supersede', $replaced),
            $this->fields() + ['image' => $this->photo(), 'reason' => 'Foto desenfocada'], self::JSON)->assertCreated();
        $this->actingAs($analist)->patchJson(route('arbacia-larval-stage.analyses.void', $voided), ['reason' => 'Réplica equivocada'])->assertOk();
        $this->apiDown = true;
        $failed = $this->upload($analist, $bioassay);
        $this->assertSame(ImageAnalysis::STATUS_FAILED, $failed->status);
        $sheet = $bioassay->fresh()->rows_data;

        $this->review($analist, $replaced, [['action' => 'discard', 'instance_id' => 1]])
            ->assertStatus(409)
            ->assertJsonPath('message', "No se registró tu cambio: la foto 1 ya estaba reemplazada por {$analist->name} el "
                . $replaced->fresh()->voided_at->format('d/m/Y H:i') . ' (motivo: Foto desenfocada).')
            ->assertJsonPath('replica.photos', 1);
        $this->review($analist, $voided, [], null)
            ->assertStatus(409)
            ->assertJsonPath('message', "No se registró tu cambio: la foto 2 ya estaba anulada por {$analist->name} el "
                . $voided->fresh()->voided_at->format('d/m/Y H:i') . ' (motivo: Réplica equivocada).');
        $this->review($analist, $failed, [], null)
            ->assertStatus(409)
            ->assertJsonPath('message', 'No se puede revisar la foto 4: su análisis falló y no tiene resultado de la IA. Reemplázala por otra foto.');

        $this->assertSame(0, AnalysisReview::count());
        $this->assertSame($sheet, $bioassay->fresh()->rows_data);
    }

    public function test_reviews_and_their_items_cannot_be_modified_or_deleted()
    {
        $analist = $this->userWithRole('Analist');
        $analysis = $this->upload($analist, $this->larval());
        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $review = AnalysisReview::sole();
        $item = AnalysisReviewItem::sole();

        foreach ([fn () => $review->update(['total' => 99]), fn () => $review->delete(),
                  fn () => $item->update(['to_label' => 'otro']), fn () => $item->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('Se esperaba LogicException');
            } catch (LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->assertSame([28, 1], [$review->fresh()->total, AnalysisReviewItem::count()]);
        $this->assertNull($item->fresh()->to_label);
    }

    // ===== Datos para el panel =====

    public function test_panel_array_shows_the_current_count_with_and_without_review()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);

        $panel = $analysis->fresh()->toPanelArray('arbacia-larval-stage', true);
        $this->assertSame([13, 29, ['larva' => 13, 'total' => 29], null], [$panel['larva'], $panel['total'], $panel['ai'], $panel['review']]);
        $this->assertSame(route('arbacia-larval-stage.analyses.review', $analysis), $panel['review_url']);
        $this->assertNull($analysis->fresh()->toPanelArray('arbacia-larval-stage', false)['review_url']);

        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1], ['action' => 'discard', 'instance_id' => 13]])->assertCreated();
        $review = AnalysisReview::sole();

        $panel = $analysis->fresh()->toPanelArray('arbacia-larval-stage', true);
        $this->assertSame([12, 27, ['larva' => 13, 'total' => 29]], [$panel['larva'], $panel['total'], $panel['ai']]);
        $this->assertSame([
            'id' => $review->id, 'reviewer' => $analist->name, 'reviewed_at' => $review->created_at->format('d/m/Y H:i'),
            'changes' => 2, 'larva' => 12, 'total' => 27,
        ], $panel['review']);
    }

    public function test_state_returns_replica_totals_unreviewed_photos_and_the_photos_of_a_replica()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $reviewed = $this->upload($analist, $bioassay, 'control', 1);
        $this->upload($analist, $bioassay, 'control', 1);
        $this->upload($analist, $bioassay, '3', 2);
        $this->review($analist, $reviewed, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $url = route('arbacia-larval-stage.analyses.state', $bioassay);

        $response = $this->actingAs($analist)->getJson($url)
            ->assertOk()
            ->assertJson([
                'replicas' => [
                    'control|1' => ['larva' => 12 + 13, 'total' => 28 + 29, 'photos' => 2, 'reviewed' => 1, 'target' => 100, 'complete' => false],
                    '3|2' => ['larva' => 13, 'total' => 29, 'photos' => 1, 'reviewed' => 0],
                ],
                'unreviewed' => 2,
            ]);
        $this->assertArrayNotHasKey('photos', $response->json()); // sin row_key y replica no se piden fotos

        $this->actingAs($analist)->getJson("{$url}?row_key=control&replica=1")
            ->assertOk()
            ->assertJsonCount(2, 'photos')
            ->assertJsonPath('photos.0.review.changes', 1)
            ->assertJsonPath('photos.0.larva', 12)
            ->assertJsonPath('photos.1.review', null)
            ->assertJsonPath('photos.1.larva', 13);

        // Fila o réplica que no existen, o una sin la otra
        $this->actingAs($analist)->getJson("{$url}?row_key=99&replica=1")->assertStatus(422)->assertJsonValidationErrors('row_key');
        $this->actingAs($analist)->getJson("{$url}?row_key=control&replica=9")->assertStatus(422)->assertJsonValidationErrors('replica');
        $this->actingAs($analist)->getJson("{$url}?row_key=control")->assertStatus(422)->assertJsonValidationErrors('replica');

        // Sin fotos: réplicas vacías (objeto), 0 sin revisar y los indicadores del ensayo sin análisis
        $empty = $this->actingAs($analist)->getJson(route('arbacia-larval-stage.analyses.state', $this->larval()))->assertOk();
        $this->assertStringContainsString('"replicas":{}', $empty->getContent());
        $this->assertSame(['replicas', 'unreviewed', 'assay_summary'], array_keys($empty->json()));
        $this->assertSame(0, $empty->json('unreviewed'));
        $this->assertStringContainsString('Aún no hay análisis en este bioensayo.', $empty->json('assay_summary'));
    }

    public function test_state_of_a_validated_bioassay_has_no_action_urls()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $this->upload($analist, $bioassay);
        $bioassay->update(['validated_by' => $this->userWithRole('Manager')->id, 'validated_at' => now()]);

        $this->actingAs($analist)->getJson(route('arbacia-larval-stage.analyses.state', $bioassay) . '?row_key=3&replica=2')
            ->assertOk()
            ->assertJsonPath('unreviewed', 1)
            ->assertJsonPath('photos.0.review_url', null)
            ->assertJsonPath('photos.0.void_url', null);
    }

    // ===== Página de detalle =====

    // Datos que la página entrega al visor y a la revisión (<script id="analysisData">)
    private function pageData($response): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="analysisData">(.*?)</script>#s', $response->getContent(), $match));

        return json_decode($match[1], true);
    }

    private function showPage($user, ImageAnalysis $analysis)
    {
        return $this->actingAs($user)->get(route('arbacia-larval-stage.analyses.show', $analysis))->assertOk();
    }

    public function test_detail_page_with_candidates_opens_in_review_mode()
    {
        $analist = $this->userWithRole('Analist');
        $analysis = $this->upload($analist, $this->larval());

        $response = $this->showPage($analist, $analysis)
            ->assertSee('id="an_add"', false)
            ->assertSee('id="rv_save"', false)
            ->assertSee('id="rv_nochange"', false)
            ->assertSee('id="an_filter_candidates"', false)
            ->assertSee('Candidatas (3)')
            ->assertSee('Esta foto no tiene revisiones.')
            ->assertSee('js/arbacia-analysis-review.js', false);
        $data = $this->pageData($response);

        $this->assertSame(route('arbacia-larval-stage.analyses.review', $analysis), $data['reviewUrl']);
        $this->assertSame(route('arbacia-larval-stage.analyses.image', $analysis), $data['imageUrl']);
        $this->assertSame([640, 512, ['pluteus', 'otro'], 'pluteus'], [$data['width'], $data['height'], $data['classes'], $data['larvaClass']]);
        $this->assertCount(29, $data['instances']);
        $this->assertSame([30, 31, 32], array_column($data['candidates'], 'instance_id'));
        $this->assertSame([[], []], [$data['items'], $data['reviews']]);
        $this->assertSame([['larva' => 13, 'total' => 29], ['larva' => 13, 'total' => 29]], [$data['ai'], $data['current']]);
    }

    public function test_detail_page_without_candidates()
    {
        $analist = $this->userWithRole('Analist');
        $this->fixture = 'predict_no_candidates';
        $analysis = $this->upload($analist, $this->larval());

        $response = $this->showPage($analist, $analysis)
            ->assertDontSee('id="an_filter_candidates"', false)
            ->assertSee('id="rv_save"', false);
        $data = $this->pageData($response);

        $this->assertSame([], $data['candidates']);
        $this->assertCount(2, $data['instances']);
        $this->assertNotNull($data['reviewUrl']);
    }

    public function test_detail_page_starts_from_the_current_review_and_lists_the_history()
    {
        $analist = $this->userWithRole('Analist');
        $supervisor = $this->userWithRole('Supervisor');
        $analysis = $this->upload($analist, $this->larval());
        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]], 'Primera <b>revisión</b>')->assertCreated();
        $this->review($supervisor, $analysis, [
            ['action' => 'reclassify', 'instance_id' => 13, 'to_label' => 'pluteus'],
            ['action' => 'accept_candidate', 'instance_id' => 31, 'to_label' => 'otro'],
            ['action' => 'add', 'to_label' => 'pluteus', 'x' => 10.5, 'y' => 20],
        ], 'Segunda revisión')->assertCreated();
        [$first, $second] = AnalysisReview::orderBy('id')->get()->all();

        $response = $this->showPage($analist, $analysis);
        $data = $this->pageData($response);

        // Parte de las decisiones de la revisión vigente (la segunda), no de la primera
        $this->assertSame([
            ['action' => 'reclassify', 'instance_id' => 13, 'from_label' => 'otro', 'to_label' => 'pluteus', 'x' => null, 'y' => null],
            ['action' => 'accept_candidate', 'instance_id' => 31, 'from_label' => 'otro', 'to_label' => 'otro', 'x' => null, 'y' => null],
            ['action' => 'add', 'instance_id' => null, 'from_label' => null, 'to_label' => 'pluteus', 'x' => 10.5, 'y' => 20],
        ], $data['items']);
        $this->assertSame(['larva' => 15, 'total' => 31], $data['current']);
        $this->assertSame(['larva' => 13, 'total' => 29], $data['ai']);

        // Historial, de la más reciente a la más antigua
        $this->assertSame([
            ['id' => $second->id, 'reviewer' => $supervisor->name, 'reviewed_at' => $second->created_at->format('d/m/Y H:i'),
             'changes' => 3, 'larva' => 15, 'total' => 31, 'reason' => 'Segunda revisión'],
            ['id' => $first->id, 'reviewer' => $analist->name, 'reviewed_at' => $first->created_at->format('d/m/Y H:i'),
             'changes' => 1, 'larva' => 12, 'total' => 28, 'reason' => 'Primera <b>revisión</b>'],
        ], $data['reviews']);

        // El motivo va solo dentro del JSON y escapado (el script lo inserta con textContent)
        $response->assertDontSee('Primera <b>revisión</b>', false);
    }

    public function test_detail_page_is_read_only_when_the_bioassay_is_validated()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);
        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $bioassay->update(['validated_by' => $this->userWithRole('Manager')->id, 'validated_at' => now()]);

        $response = $this->showPage($analist, $analysis)
            ->assertSee('Bioensayo validado: la revisión queda en solo lectura.')
            ->assertDontSee('id="an_add"', false)
            ->assertDontSee('id="rv_save"', false)
            ->assertDontSee('id="rv_reason"', false);
        $data = $this->pageData($response);

        $this->assertNull($data['reviewUrl']);
        $this->assertSame('discard', $data['items'][0]['action']); // la revisión vigente se ve igual
        $this->assertCount(1, $data['reviews']);
    }

    public function test_detail_page_of_a_replaced_photo_is_read_only_and_keeps_its_review()
    {
        $analist = $this->userWithRole('Analist');
        $bioassay = $this->larval();
        $analysis = $this->upload($analist, $bioassay);
        $this->review($analist, $analysis, [['action' => 'discard', 'instance_id' => 1]])->assertCreated();
        $this->actingAs($analist)->post(route('arbacia-larval-stage.analyses.supersede', $analysis),
            $this->fields() + ['image' => $this->photo(), 'reason' => 'Foto desenfocada'], self::JSON)->assertCreated();

        $response = $this->showPage($analist, $analysis)
            ->assertSee('Reemplazada por')
            ->assertDontSee('id="rv_save"', false)
            ->assertDontSee('Bioensayo validado: la revisión queda en solo lectura.');
        $data = $this->pageData($response);

        $this->assertNull($data['reviewUrl']);
        $this->assertSame(['larva' => 12, 'total' => 28], $data['current']);
        $this->assertCount(1, $data['reviews']);

        // La foto nueva se revisa desde cero
        $new = $this->pageData($this->showPage($analist, ImageAnalysis::latest('id')->first()));
        $this->assertNotNull($new['reviewUrl']);
        $this->assertSame([[], []], [$new['items'], $new['reviews']]);
    }

    public function test_panel_shows_review_state_and_the_validation_warning_is_built_from_the_totals()
    {
        $supervisor = $this->userWithRole('Supervisor');
        $bioassay = $this->larval();
        $reviewed = $this->upload($supervisor, $bioassay);
        $this->upload($supervisor, $bioassay);
        $this->review($supervisor, $reviewed, [], null)->assertCreated();

        $this->actingAs($supervisor)->get(route('arbacia-larval-stage.edit', $bioassay))
            ->assertOk()
            ->assertSee('1 de 2 fotos revisadas')
            ->assertSee('id="validateBioassayForm"', false)
            ->assertSee(json_encode(route('arbacia-larval-stage.analyses.state', $bioassay)), false)
            ->assertSee('"reviewed":1', false)
            ->assertSee(json_encode(route('arbacia-larval-stage.analyses.review', $reviewed)), false);
    }
}
