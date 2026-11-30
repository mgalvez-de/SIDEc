<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Candidatas de API_larvas (desde la versión 0.4.0, con candidates=true): detecciones con confianza entre
 * candidate_conf y conf, que no entran en el conteo de la IA y que el operador puede aceptar al revisar la
 * foto. Se guardan en el mismo insert que el resto de la respuesta; quedan en null en las fotos analizadas
 * con una versión anterior de la API.
 */
class AddCandidatesToImageAnalysesTable extends Migration
{
    public function up()
    {
        Schema::table('image_analyses', function (Blueprint $table) {
            $table->decimal('candidate_conf', 4, 3)->nullable()->after('iou'); // Tomado de "params" de la respuesta
            $table->json('candidates')->nullable()->after('instances');      // Mismo formato que instances
        });
    }

    public function down()
    {
        Schema::table('image_analyses', function (Blueprint $table) {
            $table->dropColumn(['candidate_conf', 'candidates']);
        });
    }
}
