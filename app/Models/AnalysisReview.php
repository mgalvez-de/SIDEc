<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Revisión del operador sobre el resultado de la IA de una foto (ImageAnalysis), con el conjunto completo
 * de sus decisiones (items) y el conteo calculado por el servidor (App\Services\AnalysisReviewer).
 *
 * Solo se inserta: no se edita ni se borra. Una revisión nueva reemplaza a la anterior (replaces_review_id)
 * y la vigente de una foto es la más reciente.
 */
class AnalysisReview extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'counts_by_class' => 'array',
        'larva' => 'integer',
        'total' => 'integer',
        'decision_count' => 'integer',
    ];

    protected static function booted()
    {
        static::updating(function () {
            throw new LogicException('Una revisión no se modifica: se registra una nueva.');
        });

        static::deleting(function () {
            throw new LogicException('Las revisiones no se borran.');
        });
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function items()
    {
        return $this->hasMany(AnalysisReviewItem::class)->orderBy('id');
    }

    // Revisiones vigentes (la más reciente de cada foto) de las fotos de $analyses, una consulta de ImageAnalysis
    public function scopeCurrentOf($query, $analyses)
    {
        $latest = self::query()->selectRaw('max(id)')
            ->whereIn('image_analysis_id', (clone $analyses)->select('image_analyses.id'))
            ->groupBy('image_analysis_id');

        return $query->whereIn('id', $latest);
    }

    // La revisión como la muestran el panel y la respuesta del endpoint de revisión
    public function toPanelArray(): array
    {
        return [
            'id' => $this->id,
            'reviewer' => optional($this->reviewer)->name,
            'reviewed_at' => optional($this->created_at)->format('d/m/Y H:i'),
            'changes' => $this->decision_count,
            'larva' => $this->larva,
            'total' => $this->total,
        ];
    }
}
