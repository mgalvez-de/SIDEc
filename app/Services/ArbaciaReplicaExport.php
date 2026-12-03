<?php

namespace App\Services;

use App\Models\ImageAnalysis;
use Illuminate\Database\Eloquent\Model;

/**
 * CSV con los conteos del sistema por réplica de un ensayo de Arbacia, para compararlos con el conteo
 * manual del laboratorio.
 *
 * Una fila por réplica con fotos vigentes, en el orden de la planilla. Cada fila trae dos conteos:
 * ia_* es la suma del resultado de la IA de las fotos vigentes, sin revisión del operador; planilla_* es lo
 * que queda en la planilla con las revisiones vigentes (ArbaciaReplicaCounts::totals()). Los análisis
 * fallidos, anulados y reemplazados no entran. No lleva nombres de archivo ni datos de clientes.
 *
 * Formato para Excel en español
 */
class ArbaciaReplicaExport
{
    public const COLUMNS = [
        'bioensayo_id', 'ensayo', 'fecha_ensayo', 'validado_el',
        'fila', 'fila_nombre', 'concentracion',
        'replica',
        'ia_pluteus', 'ia_total', 'ia_porcentaje',
        'planilla_pluteus', 'planilla_total', 'planilla_porcentaje',
        'fotos_vigentes', 'fotos_revisadas',
        'modelo',
    ];

    private const BOM = "\u{FEFF}";
    private const DELIMITER = ';';
    private const EOL = "\r\n";

    /** @var ArbaciaReplicaCounts */
    private $counts;

    public function __construct(ArbaciaReplicaCounts $counts)
    {
        $this->counts = $counts;
    }

    /**
     * Filas del CSV (columna => texto), ordenadas por fila de la planilla y réplica.
     * Sin réplicas con fotos vigentes (o en una planilla sin larva_class), no hay filas.
     *
     * @return array<int, array<string, string>>
     */
    public function rows(Model $bioassay, string $section): array
    {
        $config = ImageAnalysis::SECTIONS[$section];
        $totals = $this->counts->totals($bioassay);
        if (! $totals) {
            return [];
        }

        // Conteo de la IA y modelos de las fotos vigentes de cada réplica
        $ai = [];
        $models = [];
        $analyses = ImageAnalysis::forBioassay($bioassay)->current()
            ->get(['id', 'row_key', 'replica', 'summary', 'model_file', 'model_sha256']);
        foreach ($analyses as $analysis) {
            $key = "{$analysis->row_key}|{$analysis->replica}";
            $counts = $analysis->aiCounts($config['larva_class']);
            $ai[$key]['larva'] = ($ai[$key]['larva'] ?? 0) + (int) $counts['larva'];
            $ai[$key]['total'] = ($ai[$key]['total'] ?? 0) + (int) $counts['total'];
            if ($analysis->model_file) {
                $models[$key][] = $analysis->model_file . ' (' . substr((string) $analysis->model_sha256, 0, 8) . ')';
            }
        }

        $rowOrder = array_flip($config['rows']);
        uasort($totals, fn ($a, $b) => [$rowOrder[$a['row_key']] ?? PHP_INT_MAX, $a['replica']] <=> [$rowOrder[$b['row_key']] ?? PHP_INT_MAX, $b['replica']]);

        $assay = [
            'bioensayo_id' => (string) $bioassay->getKey(),
            'ensayo' => (string) $bioassay->sample,
            'fecha_ensayo' => $this->dateTime($bioassay->bioassay_start),
            'validado_el' => $this->dateTime($bioassay->validated_at),
        ];

        $rows = [];
        foreach ($totals as $key => $replica) {
            $rowKey = $replica['row_key'];
            $iaLarva = $ai[$key]['larva'] ?? 0;
            $iaTotal = $ai[$key]['total'] ?? 0;
            $replicaModels = array_unique($models[$key] ?? []);
            sort($replicaModels);

            $rows[] = $assay + [
                'fila' => $rowKey,
                'fila_nombre' => ImageAnalysis::rowLabel($section, $rowKey),
                'concentracion' => $rowKey === 'control' ? '' : (string) ($bioassay->rows_data[$rowKey]['concentration'] ?? ''),
                'replica' => (string) $replica['replica'],
                'ia_pluteus' => (string) $iaLarva,
                'ia_total' => (string) $iaTotal,
                'ia_porcentaje' => $this->decimal($this->counts->percent($iaLarva, $iaTotal)),
                'planilla_pluteus' => (string) $replica['larva'],
                'planilla_total' => (string) $replica['total'],
                'planilla_porcentaje' => $this->decimal($replica['percent']),
                'fotos_vigentes' => (string) $replica['photos'],
                'fotos_revisadas' => (string) $replica['reviewed'],
                'modelo' => implode(' + ', $replicaModels),
            ];
        }

        return $rows;
    }

    // El archivo completo: BOM, cabecera y una línea por réplica, cada una terminada en CRLF
    public function csv(Model $bioassay, string $section): string
    {
        $lines = [$this->line(self::COLUMNS)];
        foreach ($this->rows($bioassay, $section) as $row) {
            $lines[] = $this->line($row);
        }

        return self::BOM . implode('', $lines);
    }

    // conteos_ia_<ensayo>_<AAAA-MM-DD>.csv; sin código de muestra, el id del bioensayo
    public function fileName(Model $bioassay, \DateTimeInterface $date): string
    {
        $assay = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim((string) $bioassay->sample)) ?: 'bioensayo-' . $bioassay->getKey();

        return "conteos_ia_{$assay}_{$date->format('Y-m-d')}.csv";
    }

    // Una línea del CSV; entre comillas los valores con separador, comillas o saltos de línea
    private function line(array $values): string
    {
        $fields = array_map(function ($value) {
            $value = (string) $value;

            return preg_match('/[;"\r\n]/', $value) ? '"' . str_replace('"', '""', $value) . '"' : $value;
        }, array_values($values));

        return implode(self::DELIMITER, $fields) . self::EOL;
    }

    // Coma decimal con 2 decimales, sin separador de miles; vacío si no hay valor
    private function decimal(?float $value): string
    {
        return $value === null ? '' : number_format($value, 2, ',', '');
    }

    private function dateTime($value): string
    {
        return $value ? $value->format('Y-m-d H:i') : '';
    }
}
