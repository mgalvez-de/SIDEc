<?php

namespace App\Http\Controllers;

use App\Models\AnalysisReview;
use App\Models\AnalysisReviewItem;
use App\Models\ImageAnalysis;
use App\Models\OpticalConfiguration;
use App\Models\User;
use App\Services\AnalysisReviewer;
use App\Services\ArbaciaAnalysisSummary;
use App\Services\ArbaciaReplicaCounts;
use App\Services\ArbaciaReplicaExport;
use App\Services\LarvasApi\LarvasApiClient;
use App\Services\LarvasApi\LarvasApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fotografías de las réplicas de Arbacia analizadas con API_larvas.
 *
 * Cada foto se guarda en el disco privado, se envía a la API y se registra UNA sola vez en
 * image_analyses, con la respuesta completa o con el error. Reemplazar o anular una foto no
 * borra nada: la anterior queda "superseded" con su motivo. Después de cada cambio, la réplica se
 * recalcula con sus fotos vigentes y el resultado se escribe en la planilla (ArbaciaReplicaCounts).
 * Una réplica acepta fotos hasta llegar a config('larvas_api.replica_target') individuos.
 * El operador puede revisar el resultado de la IA de una foto vigente (AnalysisReviewer): la revisión se
 * guarda aparte y, desde ese momento, la foto aporta a la réplica el conteo revisado.
 * Subir, reemplazar, anular y revisar responden JSON al panel de la planilla, con la réplica y sus fotos al día.
 * El estado (state) trae además los indicadores del ensayo (ArbaciaAnalysisSummary) para el modal de la planilla.
 */
class ArbaciaImageAnalysisController extends Controller
{
    /** @var LarvasApiClient */
    private $client;

    /** @var ArbaciaReplicaCounts */
    private $counts;

    /** @var AnalysisReviewer */
    private $reviewer;

    /** @var ArbaciaAnalysisSummary */
    private $summary;

    /** @var ArbaciaReplicaExport */
    private $export;

    public function __construct(LarvasApiClient $client, ArbaciaReplicaCounts $counts, AnalysisReviewer $reviewer, ArbaciaAnalysisSummary $summary, ArbaciaReplicaExport $export)
    {
        $this->client = $client;
        $this->counts = $counts;
        $this->reviewer = $reviewer;
        $this->summary = $summary;
        $this->export = $export;
    }

    // Subir y analizar una foto de una réplica. El panel envía las fotos de a una y espera JSON.
    public function store(Request $request, $bioassay)
    {
        $section = $this->section($request);
        $record = $this->bioassay($section, $bioassay);
        $this->authorize('update', $record);

        $data = $this->validatePhoto($request, $section, true);
        $rowKey = $data['row_key'];
        $replicaNumber = (int) $data['replica'];
        $sha256 = $this->uniquePhotoSha256($request, $section, $record);

        // Si dos personas suben a la misma réplica a la vez, ambas fotos pasan esta revisión y la réplica
        // puede quedar sobre la meta. Se acepta: el total refleja lo que se contó.
        $replica = $this->counts->replica($this->counts->totals($record), $rowKey, $replicaNumber);
        if ($replica['complete']) {
            throw ValidationException::withMessages([
                'replica' => "La réplica ya llegó a {$replica['target']} individuos ({$replica['total']}). Para cambiar una foto, reemplázala o anúlala.",
            ]);
        }

        [$analysis, $warning] = $this->analyze($request, $record, $data, $sha256, $rowKey, $replicaNumber);
        $totals = $this->counts->applyToSheet($record);

        return $this->jsonResult($section, $record, $analysis, $totals, $this->resultMessage($section, $analysis, 'Foto analizada'), $warning, 201);
    }

    /**
     * Detalle del análisis: conteos, trazabilidad, polígonos, respuesta cruda y revisión del operador.
     * La revisión se edita aquí si la foto la admite (review_url de toPanelArray); si no, se muestra en solo lectura.
     */
    public function show(Request $request, ImageAnalysis $analysis)
    {
        $section = $this->section($request);
        $this->ensureBelongs($analysis, $section);

        $record = $analysis->analyzable;
        $chain = $this->replacementChain($analysis);
        $panel = $analysis->toPanelArray($section, $record && $request->user()->can('update', $record));
        $reviews = $analysis->reviews()->with(['reviewer', 'items'])->get()->reverse()->values(); // la más reciente primero

        return view('bioassays.arbacia.analyses.show', compact('analysis', 'section', 'record', 'chain', 'panel', 'reviews'));
    }

    // La fotografía original, desde el disco privado, verificando que no haya cambiado
    public function image(Request $request, ImageAnalysis $analysis)
    {
        $this->ensureBelongs($analysis, $this->section($request));

        $disk = Storage::disk(config('larvas_api.disk'));
        abort_unless($disk->exists($analysis->image_path), 404, 'No se encontró el archivo de la imagen.');

        $path = $disk->path($analysis->image_path);
        if (! hash_equals($analysis->image_sha256, hash_file('sha256', $path))) {
            Log::critical('Imagen alterada: el SHA-256 del archivo no coincide con el registrado', [
                'analysis' => $analysis->uuid, 'path' => $analysis->image_path,
            ]);
            abort(500, 'La imagen guardada no coincide con su registro (SHA-256). Avise al Supervisor.');
        }

        return response()->file($path, [
            'Content-Type' => $analysis->image_mime,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // Reemplazar una foto por otra (misma fila y réplica). La anterior queda reemplazada solo si la nueva se analiza bien.
    public function supersede(Request $request, ImageAnalysis $analysis)
    {
        $section = $this->section($request);
        $this->ensureBelongs($analysis, $section);
        $record = $this->bioassay($section, $analysis->analyzable_id);
        $this->authorize('update', $record);

        if (! $analysis->canBeReplaced()) {
            return $this->alreadyReplaced($section, $record, $analysis);
        }

        $data = $this->validatePhoto($request, $section, false);
        $reason = $data['reason'];
        $sha256 = $this->uniquePhotoSha256($request, $section, $record);

        [$new, $warning] = $this->analyze($request, $record, $data, $sha256, $analysis->row_key, (int) $analysis->replica);

        if ($new->status !== ImageAnalysis::STATUS_COMPLETED) {
            $message = $this->resultMessage($section, $new, 'Foto de reemplazo', 'La foto anterior sigue vigente.');

            return $this->jsonResult($section, $record, $new, $this->counts->totals($record), $message, $warning, 201);
        }

        $replaced = DB::transaction(function () use ($analysis, $new, $reason) {
            $current = ImageAnalysis::whereKey($analysis->id)->lockForUpdate()->first();
            if (! $current->canBeReplaced()) {
                return false; // otra persona la reemplazó en paralelo: la nueva queda como foto adicional
            }

            $current->update([
                'status' => ImageAnalysis::STATUS_SUPERSEDED,
                'superseded_by_id' => $new->id,
                'void_reason' => $reason,
                'voided_by' => auth()->id(),
                'voided_at' => now(),
            ]);

            return true;
        });
        $totals = $this->counts->applyToSheet($record);

        $extra = $replaced ? null : 'La foto anterior ya había sido reemplazada por otra persona: la nueva quedó como una foto adicional de la réplica.';

        return $this->jsonResult($section, $record, $new, $totals, $this->resultMessage($section, $new, 'Foto reemplazada', $extra), $warning, 201);
    }

    // Anular una foto (ej. quedó en la réplica equivocada). Queda registrada con su motivo.
    public function void(Request $request, ImageAnalysis $analysis)
    {
        $section = $this->section($request);
        $this->ensureBelongs($analysis, $section);
        $record = $this->bioassay($section, $analysis->analyzable_id);
        $this->authorize('update', $record);

        if (! $analysis->canBeReplaced()) {
            return $this->alreadyReplaced($section, $record, $analysis);
        }

        $data = $request->validate(
            ['reason' => 'required|string|min:5|max:1000'],
            [],
            ['reason' => 'motivo']
        );

        $voided = DB::transaction(function () use ($analysis, $data) {
            $current = ImageAnalysis::whereKey($analysis->id)->lockForUpdate()->first();
            if (! $current->canBeReplaced()) {
                return false; // otra persona la reemplazó o anuló en paralelo
            }

            $current->update([
                'status' => ImageAnalysis::STATUS_SUPERSEDED,
                'void_reason' => $data['reason'],
                'voided_by' => auth()->id(),
                'voided_at' => now(),
            ]);

            return true;
        });
        if (! $voided) {
            return $this->alreadyReplaced($section, $record, $analysis);
        }

        $totals = $this->counts->applyToSheet($record);
        $message = 'Foto anulada: ' . $this->photoName($section, $analysis) . '. Queda registrada con su motivo.';

        return $this->jsonResult($section, $record, $analysis->fresh(), $totals, $message, null, 200);
    }

    /**
     * Revisar el resultado de la IA de una foto vigente. Recibe JSON con reason e items (el conjunto
     * completo de decisiones; vacío = revisión sin cambios). La revisión nueva reemplaza a la anterior.
     */
    public function review(Request $request, ImageAnalysis $analysis)
    {
        $section = $this->section($request);
        $this->ensureBelongs($analysis, $section);
        $record = $this->bioassay($section, $analysis->analyzable_id);
        $this->authorize('update', $record);

        if ($analysis->status !== ImageAnalysis::STATUS_COMPLETED) {
            return $this->notReviewable($section, $record, $analysis);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'min:5', 'max:1000', 'required_with:items.0'],
            'items' => ['present', 'array'],
            'items.*' => ['array'],
            'items.*.action' => ['required', Rule::in(AnalysisReviewItem::ACTIONS)],
            'items.*.instance_id' => ['nullable', 'integer', 'min:1', 'required_unless:items.*.action,' . AnalysisReviewItem::ADD],
            'items.*.to_label' => ['nullable', 'string', 'max:50', 'required_unless:items.*.action,' . AnalysisReviewItem::DISCARD],
            'items.*.x' => ['nullable', 'numeric', 'required_if:items.*.action,' . AnalysisReviewItem::ADD],
            'items.*.y' => ['nullable', 'numeric', 'required_if:items.*.action,' . AnalysisReviewItem::ADD],
        ], [
            'reason.required_with' => 'El motivo es obligatorio cuando la revisión tiene decisiones.',
            'items.present' => 'Falta la lista de decisiones (items). En una revisión sin cambios, envíala vacía.',
            'items.*.instance_id.required_unless' => 'Falta el instance_id de la detección o la candidata.',
            'items.*.to_label.required_unless' => 'Falta la clase decidida (to_label).',
            'items.*.x.required_if' => 'Un individuo agregado necesita su punto (x, y).',
            'items.*.y.required_if' => 'Un individuo agregado necesita su punto (x, y).',
        ], [
            'reason' => 'motivo',
            'items' => 'decisiones',
            'items.*.action' => 'acción',
            'items.*.instance_id' => 'instance_id',
            'items.*.to_label' => 'clase',
        ]);

        $larvaClass = ImageAnalysis::SECTIONS[$section]['larva_class'] ?? null;
        $evaluated = $this->reviewer->evaluate($analysis, $larvaClass, $data['items']);

        $review = $this->reviewer->record($analysis, auth()->id(), $data['reason'] ?? null, $evaluated);
        if (! $review) {
            return $this->notReviewable($section, $record, $analysis); // anulada o reemplazada en paralelo
        }

        $totals = $this->counts->applyToSheet($record);
        $analysis = $analysis->fresh();
        $ai = $analysis->aiCounts($larvaClass);
        $message = ($review->decision_count ? 'Revisión registrada' : 'Revisión sin cambios registrada') . ': '
            . $this->photoName($section, $analysis) . ". Conteo revisado: {$this->countText($review->larva, $review->total)}"
            . " (IA: {$this->countText($ai['larva'], $ai['total'])}).";

        return response()->json([
            'message' => $message,
            'review' => $this->reviewDetail($review, $analysis, $ai),
            'analysis' => $analysis->toPanelArray($section, true),
        ] + $this->replicaState($section, $record, $analysis, $totals), 201);
    }

    /**
     * Estado del análisis de imágenes del bioensayo: los totales de todas las réplicas, cuántas fotos
     * vigentes no tienen revisión y los indicadores del ensayo ya dibujados (assay_summary, para el modal
     * «Indicadores IA»). Con row_key y replica, también las fotos de esa réplica.
     */
    public function state(Request $request, $bioassay)
    {
        $section = $this->section($request);
        $record = $this->bioassay($section, $bioassay);
        $config = ImageAnalysis::SECTIONS[$section];

        $data = $request->validate([
            'row_key' => ['nullable', 'required_with:replica', Rule::in($config['rows'])],
            'replica' => ['nullable', 'required_with:row_key', 'integer', 'between:1,' . $config['replicas']],
        ], [], ['row_key' => 'fila', 'replica' => 'réplica']);

        $response = [
            'replicas' => (object) $this->counts->totals($record),
            'unreviewed' => ImageAnalysis::forBioassay($record)->current()->doesntHave('reviews')->count(),
            'assay_summary' => $this->assaySummaryHtml($record),
        ];

        if (isset($data['row_key'])) {
            $canModify = $request->user()->can('update', $record);
            $response['photos'] = ImageAnalysis::forPanel($record, $section, $canModify, $data['row_key'], (int) $data['replica'])->all();
        }

        return response()->json($response);
    }

    /**
     * CSV con los conteos del sistema por réplica (IA y planilla), para compararlos con el conteo manual.
     * Solo Supervisor y Jefe de Área. Sin fotos vigentes, el archivo trae solo la cabecera.
     */
    public function csv(Request $request, $bioassay)
    {
        $section = $this->section($request);
        $record = $this->bioassay($section, $bioassay);
        abort_unless($request->user()->hasAnyRole(User::ADMIN_ROLES), 403);

        $csv = $this->export->csv($record, $section);

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, $this->export->fileName($record, now()), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ===================================================================

    private function section(Request $request): string
    {
        $section = $request->route('tipo');
        abort_unless(ImageAnalysis::sectionEnabled($section), 404); // ver larvas_api.enabled_sections

        return $section;
    }

    private function bioassay(string $section, $id): Model
    {
        return ImageAnalysis::SECTIONS[$section]['model']::findOrFail($id);
    }

    private function ensureBelongs(ImageAnalysis $analysis, string $section): void
    {
        abort_unless($analysis->analyzable_type === ImageAnalysis::SECTIONS[$section]['model'], 404);
    }

    private function validatePhoto(Request $request, string $section, bool $isNew): array
    {
        $config = ImageAnalysis::SECTIONS[$section];

        $rules = [
            'image' => ['required', 'file', 'mimes:' . implode(',', config('larvas_api.mimes')), 'max:' . config('larvas_api.max_kb')],
            'microscope_id' => ['required', Rule::exists('equipment', 'id')->where('type', 'microscope')->where('status', 'active')->whereNull('deleted_at')],
            'camera_id' => ['required', Rule::exists('equipment', 'id')->where('type', 'camera')->where('status', 'active')->whereNull('deleted_at')],
            'magnification' => ['required', 'string', 'max:20'],
            'fixative' => ['required', Rule::in(array_keys(config('larvas_api.fixatives')))],
            'captured_at' => ['nullable', 'date', 'before_or_equal:now'],
            'requested_um' => ['nullable', 'boolean'],
            'optical_configuration_id' => ['nullable', 'required_if:requested_um,1', Rule::exists('optical_configurations', 'id')->where('status', 'active')],
        ];

        if ($isNew) {
            $rules['row_key'] = ['required', Rule::in($config['rows'])];
            $rules['replica'] = ['required', 'integer', 'between:1,' . $config['replicas']];
        } else {
            $rules['reason'] = ['required', 'string', 'min:5', 'max:1000'];
        }

        return $request->validate($rules, [
            'image.mimes' => 'La imagen debe ser JPG, PNG o BMP.',
            'image.max' => 'La imagen no puede superar los 20 MB.',
            'optical_configuration_id.required_if' => 'Para medir en µm hay que elegir la configuración óptica calibrada.',
        ], [
            'image' => 'imagen',
            'microscope_id' => 'microscopio',
            'camera_id' => 'cámara',
            'magnification' => 'aumento',
            'fixative' => 'fijador',
            'captured_at' => 'fecha de captura',
            'optical_configuration_id' => 'configuración óptica',
            'row_key' => 'fila',
            'replica' => 'réplica',
            'reason' => 'motivo',
        ]);
    }

    /**
     * SHA-256 de la foto subida. La rechaza si ya hay una foto vigente idéntica en el bioensayo
     * (cualquier fila o réplica); las fallidas, reemplazadas o anuladas no cuentan.
     */
    private function uniquePhotoSha256(Request $request, string $section, Model $record): string
    {
        $sha256 = hash_file('sha256', $request->file('image')->getRealPath());

        $existing = ImageAnalysis::forBioassay($record)->current()->where('image_sha256', $sha256)->first();
        if ($existing) {
            throw ValidationException::withMessages([
                'image' => 'Esta foto ya está analizada en ' . ImageAnalysis::rowLabel($section, $existing->row_key)
                    . ", réplica {$existing->replica}, foto {$existing->photo_number}.",
            ]);
        }

        return $sha256;
    }

    /**
     * Guarda la imagen, la analiza y registra el resultado (una sola inserción).
     *
     * @return array{0: ImageAnalysis, 1: string|null} [análisis, advertencia]
     */
    private function analyze(Request $request, Model $record, array $data, string $sha256, string $rowKey, int $replica): array
    {
        [$optical, $calibration, $warning] = $this->opticalSetup($data);

        $file = $request->file('image');
        $uuid = (string) Str::uuid();
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->extension() ?: 'img'));

        // 1) La imagen original al disco privado, verificando que quedó idéntica
        $disk = Storage::disk(config('larvas_api.disk'));
        $path = $disk->putFileAs(config('larvas_api.directory') . '/' . now()->format('Y/m'), $file, "{$uuid}.{$extension}");
        if (! $path || ! hash_equals($sha256, (string) hash_file('sha256', $disk->path($path)))) {
            Log::error('No se pudo guardar la imagen del análisis', ['uuid' => $uuid, 'path' => $path]);
            abort(500, 'No se pudo guardar la imagen en el servidor.');
        }
        [$width, $height] = @getimagesize($disk->path($path)) ?: [null, null];

        $attributes = [
            'uuid' => $uuid,
            'analyzable_type' => get_class($record),
            'analyzable_id' => $record->getKey(),
            'sample_entry_id' => $record->sample_entry_id,
            'row_key' => $rowKey,
            'replica' => $replica,
            'photo_number' => ImageAnalysis::nextPhotoNumber($record, $rowKey, $replica),
            'requested_um' => (bool) ($data['requested_um'] ?? false),
            'microscope_id' => $data['microscope_id'],
            'camera_id' => $data['camera_id'],
            'magnification' => $data['magnification'],
            'optical_configuration_id' => optional($optical)->id,
            'optical_calibration_id' => optional($calibration)->id,
            'um_per_px' => optional($calibration)->um_per_px,
            'fixative' => $data['fixative'],
            'captured_at' => $data['captured_at'] ?? null,
            'image_path' => $path,
            'image_sha256' => $sha256,
            'image_original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'image_mime' => $file->getMimeType() ?: 'application/octet-stream',
            'image_size_bytes' => $file->getSize(),
            'image_width' => $width,
            'image_height' => $height,
            'performed_by' => auth()->id(),
        ];

        // 2) Análisis en API_larvas
        try {
            $result = $this->client->predict($disk->path($path), $file->getClientOriginalName(), $sha256, $calibration ? (float) $calibration->um_per_px : null);
            $attributes += $result->toAttributes() + ['status' => ImageAnalysis::STATUS_COMPLETED];
        } catch (LarvasApiException $e) {
            $attributes += [
                'status' => ImageAnalysis::STATUS_FAILED,
                'http_status' => $e->httpStatus,
                'error_code' => $e->errorCode,
                'error_message' => Str::limit($e->getMessage(), 2000),
                'raw_response' => $e->rawBody,
                'response_sha256' => $e->rawBody !== null ? hash('sha256', $e->rawBody) : null,
                'round_trip_ms' => $e->roundTripMs !== null ? round($e->roundTripMs, 1) : null,
            ];
        }

        // 3) Registro único
        return [ImageAnalysis::create($attributes), $warning];
    }

    /**
     * Configuración óptica y calibración. La calibración vigente se exige solo si se piden medidas en µm.
     *
     * @return array{0: OpticalConfiguration|null, 1: \App\Models\OpticalCalibration|null, 2: string|null}
     */
    private function opticalSetup(array $data): array
    {
        $optical = ! empty($data['optical_configuration_id']) ? OpticalConfiguration::find($data['optical_configuration_id']) : null;
        if (! $optical) {
            return [null, null, null];
        }

        if ((int) $optical->microscope_id !== (int) $data['microscope_id'] || (int) $optical->camera_id !== (int) $data['camera_id']) {
            throw ValidationException::withMessages([
                'optical_configuration_id' => 'La configuración óptica no corresponde al microscopio y la cámara elegidos.',
            ]);
        }

        $calibration = $optical->calibrationValidAt($data['captured_at'] ?? now());

        if (! empty($data['requested_um'])) {
            if (! $calibration) {
                throw ValidationException::withMessages([
                    'optical_configuration_id' => 'La configuración óptica no tiene una calibración vigente para la fecha de captura: no se puede medir en µm.',
                ]);
            }

            return [$optical, $calibration, null];
        }

        $warning = $calibration ? null : 'La configuración óptica no tiene una calibración vigente; las medidas quedaron solo en píxeles.';

        return [$optical, null, $warning];
    }

    /**
     * Resultado para el panel: la foto, su réplica (null si la planilla no recibe conteos de la IA) y la
     * lista de fotos de la réplica. Quien llega aquí ya puede modificar el bioensayo.
     */
    private function jsonResult(string $section, Model $record, ImageAnalysis $analysis, array $totals, string $message, ?string $warning, int $httpStatus)
    {
        return response()->json([
            'status' => $analysis->status,
            'message' => $message,
            'warning' => $warning,
            'analysis' => $analysis->toPanelArray($section, true),
        ] + $this->replicaState($section, $record, $analysis, $totals), $httpStatus);
    }

    // 409: la foto ya fue reemplazada o anulada. Dice quién lo hizo y devuelve la réplica al día para el panel.
    private function alreadyReplaced(string $section, Model $record, ImageAnalysis $analysis)
    {
        $analysis->refresh();
        $message = "No se registró tu cambio: la foto {$analysis->photo_number} ya estaba "
            . mb_strtolower(mb_substr($analysis->voidedText(), 0, 1)) . mb_substr($analysis->voidedText(), 1)
            . " (motivo: {$analysis->void_reason}).";

        return response()->json(['message' => $message]
            + $this->replicaState($section, $record, $analysis, $this->counts->totals($record)), 409);
    }

    // 409 al revisar: solo se revisan fotos vigentes con resultado de la IA
    private function notReviewable(string $section, Model $record, ImageAnalysis $analysis)
    {
        $analysis->refresh();
        if ($analysis->status === ImageAnalysis::STATUS_SUPERSEDED) {
            return $this->alreadyReplaced($section, $record, $analysis);
        }

        $message = "No se puede revisar la foto {$analysis->photo_number}: su análisis falló y no tiene resultado de la IA. Reemplázala por otra foto.";

        return response()->json(['message' => $message]
            + $this->replicaState($section, $record, $analysis, $this->counts->totals($record)), 409);
    }

    // La revisión creada: quién, cuándo, motivo, decisiones y los conteos de la IA y revisado
    private function reviewDetail(AnalysisReview $review, ImageAnalysis $analysis, array $ai): array
    {
        return $review->toPanelArray() + [
            'reason' => $review->reason,
            'replaces_review_id' => $review->replaces_review_id,
            'ai' => $ai + ['counts_by_class' => $analysis->summary['counts_by_class'] ?? []],
            'reviewed' => ['larva' => $review->larva, 'total' => $review->total, 'counts_by_class' => $review->counts_by_class],
            'items' => $review->items->map(fn (AnalysisReviewItem $item) => $item->only(['action', 'instance_id', 'from_label', 'to_label', 'x', 'y']))->all(),
        ];
    }

    private function countText(?int $larva, ?int $total): string
    {
        return $larva === null ? (string) $total : "{$larva} / {$total}";
    }

    /** @return array{replica: array|null, photos: array} */
    private function replicaState(string $section, Model $record, ImageAnalysis $analysis, array $totals): array
    {
        $sheetLinked = isset(ImageAnalysis::SECTIONS[$section]['larva_class']);

        return [
            'replica' => $sheetLinked ? $this->counts->replica($totals, $analysis->row_key, (int) $analysis->replica) : null,
            'photos' => ImageAnalysis::forPanel($record, $section, true, $analysis->row_key, (int) $analysis->replica)->all(),
        ];
    }

    // Indicadores del ensayo ya dibujados, para que el modal «Indicadores IA» los reemplace sin recargar
    private function assaySummaryHtml(Model $record): string
    {
        return trim(view('bioassays.arbacia._analyses_assay_summary', ['assaySummary' => $this->summary->forBioassay($record)])->render());
    }

    private function resultMessage(string $section, ImageAnalysis $analysis, string $verb, ?string $extra = null): string
    {
        $name = $this->photoName($section, $analysis);
        $extra = $extra ? " {$extra}" : '';

        if ($analysis->status === ImageAnalysis::STATUS_COMPLETED) {
            $total = $analysis->summary['total_instances'] ?? 0;

            return "{$verb}: {$name}. Instancias detectadas: {$total}.{$extra}";
        }

        return "{$verb} — {$name}: {$analysis->errorText()} (código {$analysis->error_code}). El intento quedó registrado.{$extra}";
    }

    private function photoName(string $section, ImageAnalysis $analysis): string
    {
        return ImageAnalysis::rowLabel($section, $analysis->row_key) . ", réplica {$analysis->replica}, foto {$analysis->photo_number}";
    }

    // Fotos anteriores que esta reemplazó (de la más reciente a la más antigua)
    private function replacementChain(ImageAnalysis $analysis): array
    {
        $chain = [];
        $current = $analysis->supersedes;

        while ($current && count($chain) < 50) {
            $chain[] = $current;
            $current = $current->supersedes;
        }

        return $chain;
    }
}
