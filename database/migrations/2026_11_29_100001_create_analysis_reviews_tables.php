<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión del operador sobre el resultado de la IA de una foto (image_analyses), que no se modifica.
 *
 * Cada revisión guarda el conjunto completo de sus decisiones (analysis_review_items) y el conteo que el
 * servidor calculó con ellas. Solo se insertan: una revisión nueva reemplaza a la anterior apuntándola en
 * replaces_review_id, y la vigente de una foto es la más reciente. Nada se edita ni se borra
 * (NCh-ISO/IEC 17025, 7.5 y 7.11).
 */
class CreateAnalysisReviewsTables extends Migration
{
    public function up()
    {
        Schema::create('analysis_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('image_analysis_id')->constrained('image_analyses');
            $table->foreignId('reviewed_by')->constrained('users');
            $table->text('reason')->nullable();                          // Obligatorio si hay decisiones
            $table->foreignId('replaces_review_id')->nullable()->unique()->constrained('analysis_reviews');
            $table->unsignedInteger('larva')->nullable();                // null si la planilla no define larva_class
            $table->unsignedInteger('total');
            $table->json('counts_by_class');
            $table->unsignedSmallInteger('decision_count');              // Cantidad de decisiones
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('analysis_review_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_review_id')->constrained('analysis_reviews');
            $table->string('action', 20);                                // reclassify | discard | accept_candidate | add
            $table->unsignedInteger('instance_id')->nullable();          // Detección o candidata afectada (null en add)
            $table->string('from_label', 50)->nullable();                // Clase de la IA (null en add)
            $table->string('to_label', 50)->nullable();                  // Clase decidida (null en discard)
            $table->decimal('x', 10, 2)->nullable();                     // Punto en píxeles de la imagen original (solo add)
            $table->decimal('y', 10, 2)->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('analysis_review_items');
        Schema::dropIfExists('analysis_reviews');
    }
}
