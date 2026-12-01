{{--
    Fila del resumen del panel de análisis de imágenes (_analyses_panel): una réplica con fotos.
    El servidor la dibuja con sus valores; la misma fila vacía va en un <template> que el script del
    panel copia y llena cuando una réplica recibe su primera foto.
    Variables: $key ("fila|réplica"), $order, $rowKey, $replica, $label, $current (fotos vigentes),
    $reviewed (fotos vigentes revisadas), $larva, $total, $target, $sheetLinked.
--}}
@php
    $complete = $total >= $target;
    $width = $target > 0 ? min(100, round($total / $target * 100)) : 0;
@endphp
<tr data-key="{{ $key }}" data-order="{{ $order }}">
    <th scope="row" class="js-label">{{ $label }}</th>
    <td class="text-center js-current">{{ $current }}</td>
    @if ($sheetLinked)
        <td class="text-center js-counts">{{ $larva }} / {{ $total }}</td>
        <td style="min-width: 150px;">
            <div class="progress js-progress" role="progressbar" aria-label="Avance de la réplica" aria-valuemin="0"
                aria-valuemax="{{ $target }}" aria-valuenow="{{ $total }}" style="height: 6px;">
                <div class="progress-bar {{ $complete ? 'bg-success' : '' }}" style="width: {{ $width }}%;"></div>
            </div>
            <div class="text-muted js-progress-text">{{ $total }} de {{ $target }} individuos</div>
            <div class="text-muted js-reviewed">{{ $reviewed }} de {{ $current }} {{ $current === 1 ? 'foto revisada' : 'fotos revisadas' }}</div>
        </td>
    @endif
    <td class="text-end">
        <button type="button" class="btn btn-sm btn-outline-primary text-nowrap js-open"
            data-bs-toggle="offcanvas" data-bs-target="#analysisOffcanvas"
            data-row="{{ $rowKey }}" data-replica="{{ $replica }}" aria-label="Abrir las fotos de {{ $label }}">
            <i class="bi bi-images me-1" aria-hidden="true"></i>Abrir
        </button>
    </td>
</tr>
