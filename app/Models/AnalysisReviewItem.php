<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Una decisión de una revisión (AnalysisReview). Solo se inserta: no se edita ni se borra.
 */
class AnalysisReviewItem extends Model
{
    public const RECLASSIFY = 'reclassify';             // Cambia la clase de una detección de la IA
    public const DISCARD = 'discard';                   // Quita una detección de la IA
    public const ACCEPT_CANDIDATE = 'accept_candidate'; // Agrega una candidata con la clase decidida
    public const ADD = 'add';                           // Agrega un individuo que el modelo no vio (punto x, y)

    public const ACTIONS = [self::RECLASSIFY, self::DISCARD, self::ACCEPT_CANDIDATE, self::ADD];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'instance_id' => 'integer',
        'x' => 'float',
        'y' => 'float',
    ];

    protected static function booted()
    {
        static::updating(function () {
            throw new LogicException('Una decisión de una revisión no se modifica: se registra una revisión nueva.');
        });

        static::deleting(function () {
            throw new LogicException('Las decisiones de una revisión no se borran.');
        });
    }
}
