<?php

namespace App\Services;

use App\Models\AnalysisReview;
use App\Models\AnalysisReviewItem;
use App\Models\ImageAnalysis;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revisión del operador sobre el resultado de la IA de una foto.
 *
 * El conteo revisado parte de las instances de la IA y aplica las decisiones: reclassify cambia la clase
 * de una detección, discard la quita, accept_candidate agrega una candidata con la clase decidida y add
 * agrega un individuo que el modelo no vio. El resultado de la IA no se modifica: la revisión se guarda
 * aparte (AnalysisReview y AnalysisReviewItem), con todas sus decisiones y el conteo calculado aquí.
 */
class AnalysisReviewer
{
    /**
     * Valida las decisiones contra la foto y calcula el conteo revisado.
     *
     * @param  array  $items  decisiones como llegan del endpoint (action, instance_id, to_label, x, y)
     * @return array{items: array, larva: int|null, total: int, counts_by_class: array<string, int>}
     *               items: las filas de analysis_review_items, con from_label tomado de la IA
     *
     * @throws ValidationException con un mensaje por decisión inválida (clave items.N.campo)
     */
    public function evaluate(ImageAnalysis $analysis, ?string $larvaClass, array $items): array
    {
        $classes = $analysis->modelClasses();
        $detections = $this->labelsById($analysis->instances ?? []);
        $candidates = $this->labelsById($analysis->candidates ?? []);

        $labels = $detections; // instance_id => clase; los individuos agregados no tienen id
        $added = [];
        $decided = [];
        $rows = [];
        $errors = [];

        foreach (array_values($items) as $n => $item) {
            $action = $item['action'];
            $id = isset($item['instance_id']) ? (int) $item['instance_id'] : null;
            $to = $item['to_label'] ?? null;
            $hasPoint = isset($item['x']) || isset($item['y']);
            $error = function (string $field, string $message) use (&$errors, $n) {
                $errors["items.$n.$field"] = $message;
            };

            if ($action === AnalysisReviewItem::ADD ? $id !== null : $hasPoint) {
                $action === AnalysisReviewItem::ADD
                    ? $error('instance_id', 'Un individuo agregado no lleva instance_id: se indica con su punto (x, y).')
                    : $error('x', 'Solo un individuo agregado lleva un punto (x, y).');
                continue;
            }
            if ($action === AnalysisReviewItem::DISCARD && $to !== null) {
                $error('to_label', "Descartar la detección {$id} no lleva clase.");
                continue;
            }
            if ($to !== null && ! in_array($to, $classes, true)) {
                $error('to_label', "La clase \"{$to}\" no es una clase del modelo de esta foto (" . implode(', ', $classes) . ').');
                continue;
            }

            $from = null;
            if ($action === AnalysisReviewItem::ADD) {
                $width = (int) $analysis->image_width;
                $height = (int) $analysis->image_height;
                $x = (float) $item['x'];
                $y = (float) $item['y'];
                if (! $width || ! $height) {
                    $error('x', 'No se registró el tamaño de esta imagen: no se pueden agregar individuos.');
                    continue;
                }
                if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
                    $error('x', "El punto ({$x}, {$y}) queda fuera de la imagen ({$width} × {$height} px).");
                    continue;
                }
                $added[] = $to;
            } else {
                $isCandidate = $action === AnalysisReviewItem::ACCEPT_CANDIDATE;
                $source = $isCandidate ? $candidates : $detections;
                if (! array_key_exists($id, $source)) {
                    $error('instance_id', $isCandidate
                        ? "La candidata {$id} no existe en esta foto."
                        : "La detección {$id} no existe en esta foto.");
                    continue;
                }
                if (isset($decided[$id])) {
                    $error('instance_id', ($isCandidate ? 'La candidata' : 'La detección') . " {$id} tiene más de una decisión.");
                    continue;
                }
                $decided[$id] = true;
                $from = $source[$id];

                if ($action === AnalysisReviewItem::RECLASSIFY && $to === $from) {
                    $error('to_label', "La detección {$id} ya es de la clase \"{$from}\".");
                    continue;
                }

                if ($action === AnalysisReviewItem::DISCARD) {
                    unset($labels[$id]);
                } else {
                    $labels[$id] = $to;
                }
            }

            $rows[] = [
                'action' => $action,
                'instance_id' => $id,
                'from_label' => $from,
                'to_label' => $to,
                'x' => $action === AnalysisReviewItem::ADD ? round((float) $item['x'], 2) : null,
                'y' => $action === AnalysisReviewItem::ADD ? round((float) $item['y'], 2) : null,
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $counts = array_fill_keys($classes, 0);
        foreach (array_merge(array_values($labels), $added) as $label) {
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }

        return [
            'items' => $rows,
            'larva' => $larvaClass ? (int) ($counts[$larvaClass] ?? 0) : null,
            'total' => array_sum($counts),
            'counts_by_class' => $counts,
        ];
    }

    /**
     * Registra la revisión y sus decisiones en una transacción, con la foto bloqueada. Reemplaza a la
     * revisión vigente anterior. Devuelve null si, al bloquearla, la foto ya no está vigente.
     */
    public function record(ImageAnalysis $analysis, int $userId, ?string $reason, array $evaluated): ?AnalysisReview
    {
        return DB::transaction(function () use ($analysis, $userId, $reason, $evaluated) {
            $current = ImageAnalysis::whereKey($analysis->id)->lockForUpdate()->first();
            if ($current->status !== ImageAnalysis::STATUS_COMPLETED) {
                return null;
            }

            $review = AnalysisReview::create([
                'image_analysis_id' => $current->id,
                'reviewed_by' => $userId,
                'reason' => $reason,
                'replaces_review_id' => optional($current->currentReview)->id,
                'larva' => $evaluated['larva'],
                'total' => $evaluated['total'],
                'counts_by_class' => $evaluated['counts_by_class'],
                'decision_count' => count($evaluated['items']),
            ]);
            $review->items()->createMany($evaluated['items']);

            return $review;
        });
    }

    // instance_id => clase de la IA
    private function labelsById(array $instances): array
    {
        $labels = [];
        foreach ($instances as $instance) {
            $labels[(int) $instance['instance_id']] = $instance['label'];
        }

        return $labels;
    }
}
