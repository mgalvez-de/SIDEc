<?php

namespace App\Services;

use App\Models\AnalysisReview;
use App\Models\AnalysisReviewItem;
use App\Models\ImageAnalysis;
use App\Services\LarvasApi\LarvasApiException;
use Illuminate\Database\Eloquent\Model;

/**
 * Indicadores del análisis de imágenes de un ensayo de Arbacia (modal «Indicadores IA» de la planilla).
 * Todo se calcula al momento desde image_analyses, analysis_reviews y analysis_review_items, solo con los
 * análisis del bioensayo; no hay contadores guardados.
 *
 * Cada foto registrada está en un solo estado: vigente (completed), fallida (failed), anulada (superseded
 * sin reemplazo) o reemplazada (superseded con superseded_by_id). Una foto fallida que después se anula o
 * se reemplaza deja de estar fallida, pero su intento fallido se sigue contando (failed_attempts, los
 * registros con error_code).
 * Las revisiones que cuentan son las vigentes (la más reciente de cada foto) de las fotos vigentes.
 */
class ArbaciaAnalysisSummary
{
    /** @var ArbaciaReplicaCounts */
    private $counts;

    public function __construct(ArbaciaReplicaCounts $counts)
    {
        $this->counts = $counts;
    }

    /**
     * Cifras del bioensayo.
     *
     * Conteo: en las planillas con larva_class, fotos vigentes, revisadas, larva y total son la suma de las
     * réplicas de ArbaciaReplicaCounts::totals(), y el % es larva / total de esa suma (en las demás, larva,
     * total y percent quedan en null).
     * Correcciones: decisiones sobre detecciones de la IA (reclasificar y descartar) de las revisiones
     * vigentes, sobre el total de detecciones de la IA de esas mismas fotos. Agregar y aceptar candidata
     * suman individuos que la IA no contó: se cuentan en decisions, pero no entran en la proporción.
     * Tiempos: de los análisis con resultado de la API (vigentes, anulados o reemplazados), null sin datos.
     *
     * @return array{registered: int, photos: int, failed: int, voided: int, replaced: int, failed_attempts: int,
     *     top_failure: array{code: string, text: string, count: int}|null,
     *     reviewed: int, reviewed_with_changes: int, reviewed_without_changes: int, unreviewed: int,
     *     reviewed_percent: float|null, decisions: array<string, int>, reviewed_detections: int,
     *     corrected: int, corrected_percent: float|null, by_type: array<string, array{count: int, percent: float|null}>,
     *     linked: bool, larva_label: string|null, larva: int|null, total: int|null, percent: float|null,
     *     inference_ms: array{avg: float|null, max: float|null}, round_trip_ms: array{avg: float|null, max: float|null},
     *     models: array<int, array{file: string, sha: string, photos: int}>}
     */
    public function forBioassay(Model $bioassay): array
    {
        $analyses = ImageAnalysis::forBioassay($bioassay);
        $current = (clone $analyses)->current();
        $larvaClass = $this->larvaClass($bioassay);

        // Estados
        $states = (clone $analyses)
            ->selectRaw('status, superseded_by_id is null as voided, count(*) as total')
            ->groupBy('status', 'voided')->get();
        $count = fn (string $status, ?bool $voided = null) => (int) $states
            ->filter(fn ($row) => $row->status === $status && ($voided === null || (bool) $row->voided === $voided))
            ->sum('total');
        $photos = $count(ImageAnalysis::STATUS_COMPLETED);

        $failure = (clone $analyses)->whereNotNull('error_code')
            ->selectRaw('error_code, count(*) as total')->groupBy('error_code')
            ->orderByDesc('total')->orderBy('error_code')->first();

        // Revisiones vigentes de las fotos vigentes y sus decisiones
        $reviews = AnalysisReview::currentOf($current)
            ->selectRaw('decision_count > 0 as with_changes, count(*) as total')->groupBy('with_changes')->get();
        $withChanges = (int) $reviews->filter(fn ($row) => (bool) $row->with_changes)->sum('total');
        $withoutChanges = (int) $reviews->reject(fn ($row) => (bool) $row->with_changes)->sum('total');

        $byAction = AnalysisReviewItem::whereIn('analysis_review_id', AnalysisReview::currentOf($current)->select('id'))
            ->selectRaw('action, count(*) as total')->groupBy('action')->pluck('total', 'action');
        $decisions = collect(self::decisionLabels())->map(fn ($label, $action) => (int) ($byAction[$action] ?? 0))->all();

        // Detecciones de la IA de las fotos vigentes revisadas, y las corregidas
        $reviewedIds = AnalysisReview::currentOf($current)->pluck('image_analysis_id');
        $detections = ImageAnalysis::whereIn('id', $reviewedIds)->get(['id', 'summary'])
            ->sum(fn (ImageAnalysis $analysis) => (int) $analysis->aiCounts(null)['total']);
        $byType = [];
        foreach ([AnalysisReviewItem::RECLASSIFY, AnalysisReviewItem::DISCARD] as $action) {
            $byType[$action] = ['count' => $decisions[$action], 'percent' => $this->counts->percent($decisions[$action], $detections)];
        }
        $corrected = array_sum(array_column($byType, 'count'));

        // Conteo, igual que la planilla
        $larva = $total = null;
        $reviewed = $withChanges + $withoutChanges;
        if ($larvaClass) {
            $replicas = $this->counts->totals($bioassay);
            $larva = array_sum(array_column($replicas, 'larva'));
            $total = array_sum(array_column($replicas, 'total'));
            $photos = array_sum(array_column($replicas, 'photos'));
            $reviewed = array_sum(array_column($replicas, 'reviewed'));
        }

        $times = (clone $analyses)->whereNotNull('summary')
            ->selectRaw('avg(inference_time_ms) as inference_avg, max(inference_time_ms) as inference_max, avg(round_trip_ms) as round_trip_avg, max(round_trip_ms) as round_trip_max')
            ->first();
        $time = fn ($value) => $value === null ? null : round((float) $value, 1);

        // Modelo que analizó las fotos vigentes (normalmente uno; más de uno si se cambió a mitad del ensayo)
        $models = (clone $current)->whereNotNull('model_file')
            ->selectRaw('model_file, model_sha256, count(*) as photos')
            ->groupBy('model_file', 'model_sha256')->orderBy('model_file')->get()
            ->map(fn ($row) => ['file' => $row->model_file, 'sha' => substr((string) $row->model_sha256, 0, 8), 'photos' => (int) $row->photos])
            ->all();

        $failed = $count(ImageAnalysis::STATUS_FAILED);
        $voided = $count(ImageAnalysis::STATUS_SUPERSEDED, true);
        $replaced = $count(ImageAnalysis::STATUS_SUPERSEDED, false);

        return [
            'registered' => $photos + $failed + $voided + $replaced,
            'photos' => $photos,
            'failed' => $failed,
            'voided' => $voided,
            'replaced' => $replaced,
            'failed_attempts' => (clone $analyses)->whereNotNull('error_code')->count(),
            'top_failure' => $failure ? [
                'code' => $failure->error_code,
                'text' => LarvasApiException::MESSAGES[$failure->error_code] ?? $failure->error_code,
                'count' => (int) $failure->total,
            ] : null,
            'reviewed' => $reviewed,
            'reviewed_with_changes' => $withChanges,
            'reviewed_without_changes' => $withoutChanges,
            'unreviewed' => $photos - $reviewed,
            'reviewed_percent' => $this->counts->percent($reviewed, $photos),
            'decisions' => $decisions,
            'reviewed_detections' => $detections,
            'corrected' => $corrected,
            'corrected_percent' => $this->counts->percent($corrected, $detections),
            'by_type' => $byType,
            'linked' => $larvaClass !== null,
            'larva_label' => $larvaClass ? ImageAnalysis::classLabel($larvaClass) : null,
            'larva' => $larva,
            'total' => $total,
            'percent' => $larvaClass ? $this->counts->percent($larva, $total) : null,
            'inference_ms' => ['avg' => $time($times->inference_avg), 'max' => $time($times->inference_max)],
            'round_trip_ms' => ['avg' => $time($times->round_trip_avg), 'max' => $time($times->round_trip_max)],
            'models' => $models,
        ];
    }

    // Nombre visible de cada tipo de decisión del operador, en el orden en que se muestran
    public static function decisionLabels(): array
    {
        return [
            AnalysisReviewItem::RECLASSIFY => 'Reclasificar',
            AnalysisReviewItem::DISCARD => 'Descartar',
            AnalysisReviewItem::ADD => 'Agregar',
            AnalysisReviewItem::ACCEPT_CANDIDATE => 'Aceptar candidata',
        ];
    }

    // Clase que cuenta como larva en la planilla del bioensayo (ImageAnalysis::SECTIONS), o null
    private function larvaClass(Model $bioassay): ?string
    {
        foreach (ImageAnalysis::SECTIONS as $config) {
            if ($config['model'] === get_class($bioassay)) {
                return $config['larva_class'] ?? null;
            }
        }

        return null;
    }
}
