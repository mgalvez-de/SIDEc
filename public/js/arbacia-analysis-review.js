/**
 * Segmentación y revisión del operador en el detalle del análisis de imagen (planillas de Arbacia).
 *
 * Dibuja sobre el visor (AnalysisViewer) las detecciones de la IA, sus candidatas y los individuos
 * agregados, con las decisiones de la revisión vigente. Si la página trae reviewUrl, el operador puede
 * revisar solo con el mouse y botones visibles (no hay atajos de teclado):
 * - clic en una detección o candidata: barra con la clase («Pluteus», «Otros estadios»…), «Descartar» o «Ignorar»,
 *   «Deshacer» y «Cerrar»;
 * - «Agregar individuo»: cada clic en la imagen pone un punto de la clase elegida; un clic en un punto lo
 *   selecciona para cambiar su clase o quitarlo. No se agrega un punto dentro de una detección no descartada
 *   ni de una candidata, aunque un filtro las oculte (se selecciona, se muestra y se avisa por qué), ni a
 *   menos de 16 px de pantalla de otro (el diámetro del punto más un margen: nunca se superponen).
 * Elegir la clase que dio la IA deja la detección sin decisión; «Ignorar» deja la candidata sin contar.
 * Los contadores aplican las mismas reglas que AnalysisReviewer::evaluate() y, al guardar, muestran los
 * del servidor. Sin reviewUrl todo queda en solo lectura (zoom, filtros y tooltip siguen disponibles).
 * Los textos muestran el nombre de cada clase según data.classLabels (config larvas_api.class_labels);
 * el modelo, los filtros, los colores y lo que se envía al servidor usan la clase interna.
 */
(function () {
    const dataEl = document.getElementById('analysisData');
    const container = document.getElementById('analysisViewer');
    if (!dataEl || !container || !window.AnalysisViewer) return;

    const data = JSON.parse(dataEl.textContent);
    const NS = 'http://www.w3.org/2000/svg';
    const colorFor = window.AnalysisViewer.colorFor;
    const GRAY = '#6c757d';
    const LOW_CONFIDENCE = 0.9;
    const POINT_RADIUS = 7;  // radio en pantalla (px) de un individuo agregado
    // Distancia mínima en pantalla (px) entre puntos agregados: el diámetro más un margen, así nunca se superponen
    const MIN_POINT_DISTANCE = 2 * POINT_RADIUS + 2;
    const ADD_CLASS_KEY = 'sidec.analysis.addClass';
    const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;

    const $ = (id) => document.getElementById(id);
    const number = (value, decimals) => Number(value).toLocaleString('es-CL', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    // Nombre que se muestra para una clase interna; una clase sin entrada en el mapa se muestra tal como viene
    const classLabels = data.classLabels || {};
    const classLabel = (label) => (Object.prototype.hasOwnProperty.call(classLabels, label) ? classLabels[label] : label);
    const changesText = (n) => n === 0 ? 'sin cambios' : (n === 1 ? '1 cambio' : n + ' cambios');

    function el(tag, attributes, ...children) {
        const element = document.createElement(tag);
        Object.entries(attributes || {}).forEach(([name, value]) => {
            if (/^(aria-|data-|role$)/.test(name)) element.setAttribute(name, value);
            else element[name] = value;
        });
        element.append(...children.filter((child) => child !== null && child !== undefined));

        return element;
    }

    function svgEl(tag, attributes) {
        const element = document.createElementNS(NS, tag);
        Object.entries(attributes || {}).forEach(([name, value]) => element.setAttribute(name, value));

        return element;
    }

    let editable = data.reviewUrl !== null;

    // ===== Modelo: detecciones, candidatas e individuos agregados =====
    // label: clase vigente; null = descartada (detección), sin aceptar (candidata). history: clases anteriores.

    const elements = new Map();
    let pointSeq = 0;

    function bbox(instance) {
        if (Array.isArray(instance.polygon_xy) && instance.polygon_xy.length >= 3) {
            const xs = instance.polygon_xy.map((p) => p[0]);
            const ys = instance.polygon_xy.map((p) => p[1]);
            return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)];
        }
        return instance.bbox_xyxy;
    }

    function addPoint(x, y, label) {
        const key = 'p' + (++pointSeq);
        elements.set(key, { key, kind: 'point', label, x: Math.round(x * 100) / 100, y: Math.round(y * 100) / 100, history: [] });

        return key;
    }

    // Parte del resultado de la IA y aplica las decisiones dadas (las de la revisión vigente o las guardadas)
    function load(items) {
        elements.clear();
        data.instances.forEach((instance) => elements.set('d' + instance.instance_id, {
            key: 'd' + instance.instance_id, kind: 'detection', id: instance.instance_id, aiLabel: instance.label,
            label: instance.label, instance, box: bbox(instance), history: [],
        }));
        data.candidates.forEach((instance) => elements.set('c' + instance.instance_id, {
            key: 'c' + instance.instance_id, kind: 'candidate', id: instance.instance_id, aiLabel: instance.label,
            label: null, instance, box: bbox(instance), history: [],
        }));
        items.forEach((item) => {
            if (item.action === 'add') addPoint(item.x, item.y, item.to_label);
            const target = elements.get((item.action === 'accept_candidate' ? 'c' : 'd') + item.instance_id);
            if (item.action !== 'add' && target) target.label = item.action === 'discard' ? null : item.to_label;
        });
    }

    // La decisión de un elemento, en el formato del endpoint (null = sin decisión)
    function decisionOf(e) {
        if (e.kind === 'point') return { action: 'add', to_label: e.label, x: e.x, y: e.y };
        if (e.kind === 'candidate') return e.label ? { action: 'accept_candidate', instance_id: e.id, to_label: e.label } : null;
        if (e.label === null) return { action: 'discard', instance_id: e.id };
        return e.label !== e.aiLabel ? { action: 'reclassify', instance_id: e.id, to_label: e.label } : null;
    }

    // Todas las decisiones, en orden: detecciones, candidatas y puntos (el índice N de los errores 422)
    function decisions() {
        return Array.from(elements.values())
            .map((e) => ({ key: e.key, item: decisionOf(e) }))
            .filter((d) => d.item !== null);
    }

    const signature = () => JSON.stringify(decisions().map((d) => d.item));

    // Conteo con las reglas de AnalysisReviewer::evaluate(): las clases vigentes de todo lo que cuenta
    function liveCounts() {
        const counts = {};
        elements.forEach((e) => { if (e.label) counts[e.label] = (counts[e.label] || 0) + 1; });
        const total = Object.values(counts).reduce((a, b) => a + b, 0);

        return { larva: data.larvaClass ? (counts[data.larvaClass] || 0) : null, total };
    }

    load(data.items);
    let savedSignature = signature();
    let savedCounts = data.current;       // conteo vigente (servidor) mientras no haya cambios sin guardar
    const itemErrors = new Map();         // key → mensaje del 422
    const dirty = () => editable && signature() !== savedSignature;

    // ===== Visor =====

    const viewer = window.AnalysisViewer.create(container, {
        width: data.width,
        height: data.height,
        imageUrl: data.imageUrl,
        zoomIn: $('an_zoom_in'),
        zoomOut: $('an_zoom_out'),
        fit: $('an_zoom_fit'),
        level: $('an_zoom_level'),
        onClick,
        tooltip: tooltipLines,
    });

    function tooltipLines(key) {
        const e = elements.get(key);
        if (!e) return null;
        if (e.kind === 'point') return ['Individuo agregado · ' + classLabel(e.label), 'Posición: ' + number(e.x, 0) + ', ' + number(e.y, 0) + ' px'];

        const m = e.instance.morphometry || {};
        const lines = e.kind === 'candidate'
            ? ['Candidata #' + e.id + ' · ' + classLabel(e.aiLabel), 'Confianza: ' + number(e.instance.confidence * 100, 1) + ' %']
            : [
                '#' + e.id + ' · ' + classLabel(e.aiLabel),
                'Confianza: ' + number(e.instance.confidence * 100, 1) + ' %',
                e.instance.touching_border ? 'Toca el borde' : 'Completo (no toca el borde)',
                'Área: ' + (m.area_px != null ? number(m.area_px, 0) : '—') + ' px' + (m.area_um2 != null ? ' · ' + number(m.area_um2, 0) + ' µm²' : ''),
                'Circularidad: ' + (m.circularity != null ? number(m.circularity, 3) : '—') + ' · Solidez: ' + (m.solidity != null ? number(m.solidity, 3) : '—'),
            ];
        const state = stateText(e);
        if (state) lines.push(state);

        return lines;
    }

    function stateText(e) {
        if (e.kind === 'candidate') return e.label ? 'Revisión: aceptada como ' + classLabel(e.label) : 'Sin aceptar: no se cuenta';
        if (e.label === null) return 'Revisión: descartada';
        return e.label !== e.aiLabel ? 'Revisión: reclasificada a ' + classLabel(e.label) : null;
    }

    // ===== Dibujo =====

    const filters = { classes: new Set(data.classes), candidates: true, lowConfidence: false, onlyChanges: false };
    let selected = null;     // key del elemento seleccionado
    let adding = false;      // modo «Agregar individuo»

    function shapeFor(e) {
        const instance = e.instance;
        if (Array.isArray(instance.polygon_xy) && instance.polygon_xy.length >= 3) {
            return svgEl('polygon', { points: instance.polygon_xy.map((p) => p[0] + ',' + p[1]).join(' ') });
        }
        const [x1, y1, x2, y2] = instance.bbox_xyxy;
        return svgEl('rect', { x: x1, y: y1, width: Math.max(0, x2 - x1), height: Math.max(0, y2 - y1), class: 'an-box' });
    }

    function draw() {
        const groups = Array.from(elements.values()).map((e) => {
            const decision = decisionOf(e);
            const group = svgEl('g', { 'data-key': e.key });
            const classes = ['an-' + e.kind];
            if (decision) classes.push('is-changed');
            if (e.key === selected) classes.push('is-selected');
            if (itemErrors.has(e.key)) classes.push('is-error');

            if (e.kind === 'point') {
                const color = colorFor(e.label);
                group.append(svgEl('circle', { cx: e.x, cy: e.y, 'data-screen-r': POINT_RADIUS, fill: color, stroke: '#fff', class: 'an-dot' }));
            } else {
                const discarded = e.kind === 'detection' && e.label === null;
                const pending = e.kind === 'candidate' && e.label === null;
                const color = discarded ? GRAY : colorFor(e.label || e.aiLabel);
                if (discarded) classes.push('is-discarded');
                if (pending) classes.push('is-pending');
                group.dataset.border = e.instance.touching_border ? '1' : '0';

                const shape = shapeFor(e);
                shape.setAttribute('fill', color);
                shape.setAttribute('stroke', color);
                group.append(shape);

                const [x1, y1, x2, y2] = e.box;
                if (discarded) group.append(svgEl('line', { x1, y1, x2, y2, class: 'an-strike' }));
                // Marca de cambio (reclasificada o aceptada) en la esquina superior derecha
                if (decision && !discarded) group.append(svgEl('circle', { cx: x2, cy: y1, 'data-screen-r': 5, fill: '#fff', stroke: color, class: 'an-mark' }));
            }

            group.setAttribute('class', classes.join(' '));
            group.style.display = visible(e) ? '' : 'none';

            return group;
        });

        viewer.layer.replaceChildren(...groups);
        viewer.refresh();
    }

    function visible(e) {
        if (e.key === selected) return true;
        if (!filters.classes.has(e.label || e.aiLabel)) return false;
        if (e.kind === 'candidate' && e.label === null && !filters.candidates) return false;
        if (filters.lowConfidence && e.kind === 'detection' && e.instance.confidence >= LOW_CONFIDENCE) return false;
        if (filters.onlyChanges && decisionOf(e) === null) return false;

        return true;
    }

    // ===== Filtros =====

    document.querySelectorAll('.analysis-swatch').forEach((swatch) => { swatch.style.backgroundColor = colorFor(swatch.dataset.label); });
    document.querySelectorAll('.js-class-filter').forEach((checkbox) => checkbox.addEventListener('change', () => {
        if (checkbox.checked) filters.classes.add(checkbox.value);
        else filters.classes.delete(checkbox.value);
        draw();
    }));
    [['an_filter_candidates', 'candidates'], ['an_filter_low', 'lowConfidence'], ['an_filter_changes', 'onlyChanges']].forEach(([id, name]) => {
        const checkbox = $(id);
        if (!checkbox) return;
        filters[name] = checkbox.checked;
        checkbox.addEventListener('change', () => { filters[name] = checkbox.checked; draw(); });
    });
    const highlight = $('highlightBorder');
    if (highlight) highlight.addEventListener('change', () => container.classList.toggle('highlight-border', highlight.checked));

    // ===== Selección y barra de acciones =====

    const bar = $('an_bar');
    let barNotice = null; // aviso breve sobre la barra (por qué no se agregó un punto)

    // Punto dentro del polígono (o de la caja, si no tiene polígono) de una detección o candidata
    function contains(e, x, y) {
        const polygon = e.instance.polygon_xy;
        if (Array.isArray(polygon) && polygon.length >= 3) {
            let inside = false;
            for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
                const [xi, yi] = polygon[i];
                const [xj, yj] = polygon[j];
                if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
            }
            return inside;
        }
        const [x1, y1, x2, y2] = e.instance.bbox_xyxy;
        return x >= x1 && x <= x2 && y >= y1 && y <= y2;
    }

    // Lo que impide agregar un punto en (x, y): una detección no descartada o una candidata (aceptada o
    // pendiente), aunque un filtro las oculte, o un punto agregado a menos de MIN_POINT_DISTANCE px de
    // pantalla. Al seleccionarlo se muestra aunque esté oculto (visible() deja ver el seleccionado).
    function occupant(x, y) {
        const all = Array.from(elements.values());
        const counted = all.find((e) => e.kind !== 'point' && e.label !== null && contains(e, x, y));
        if (counted) return { element: counted, notice: 'Aquí ya hay un individuo detectado: selecciónalo para cambiar su clase.' };
        const candidate = all.find((e) => e.kind === 'candidate' && contains(e, x, y));
        if (candidate) return { element: candidate, notice: 'Aquí hay una candidata: selecciónala para aceptarla.' };

        const at = viewer.toScreen(x, y);
        const point = all.find((e) => {
            if (e.kind !== 'point') return false;
            const p = viewer.toScreen(e.x, e.y);
            return Math.hypot(p.left - at.left, p.top - at.top) < MIN_POINT_DISTANCE;
        });

        return point ? { element: point, notice: null } : null;
    }

    function onClick(key, point) {
        if (!editable) return;
        const target = key ? elements.get(key) : null;

        if (adding && !(target && target.kind === 'point')) {
            if (point.x < 0 || point.y < 0 || point.x >= data.width || point.y >= data.height) return;
            const taken = occupant(point.x, point.y);
            if (taken) {
                select(taken.element.key, taken.notice);
                return;
            }
            select(addPoint(point.x, point.y, addClass));
            changed();
            return;
        }
        if (target) select(key);
        else closeBar();
    }

    function select(key, notice) {
        selected = key;
        barNotice = notice || null;
        draw();
        renderBar();
    }

    function closeBar() {
        if (selected === null) return;
        selected = null;
        barNotice = null;
        bar.classList.add('d-none');
        draw();
    }

    function setLabel(e, label) {
        if (e.label === label) return;
        e.history.push(e.label);
        e.label = label;
        barNotice = null;
        itemErrors.delete(e.key);
        changed();
    }

    function barButton(text, ariaLabel, onPress, options) {
        const button = el('button', {
            type: 'button', textContent: text, 'aria-label': ariaLabel,
            className: 'btn btn-sm ' + ((options && options.className) || 'btn-outline-secondary'),
        });
        if (options && options.pressed !== undefined) button.setAttribute('aria-pressed', options.pressed ? 'true' : 'false');
        if (options && options.disabled) button.disabled = true;
        button.addEventListener('click', onPress);

        return button;
    }

    function renderBar() {
        const e = selected ? elements.get(selected) : null;
        if (!e) {
            bar.classList.add('d-none');
            return;
        }

        const name = e.kind === 'point' ? 'el individuo agregado' : (e.kind === 'candidate' ? 'la candidata ' + e.id : 'la detección ' + e.id);
        const title = e.kind === 'point' ? 'Individuo agregado · ' + classLabel(e.label)
            : (e.kind === 'candidate' ? 'Candidata #' + e.id : 'Detección #' + e.id) + ' · IA: ' + classLabel(e.aiLabel) + ' (' + number(e.instance.confidence * 100, 1) + ' %)';
        const state = e.kind === 'point' ? null : stateText(e);

        const buttons = data.classes.map((label) => barButton(classLabel(label), 'Marcar ' + name + ' como ' + classLabel(label),
            () => setLabel(e, label), { className: e.label === label ? 'btn-primary' : 'btn-outline-primary', pressed: e.label === label }));
        if (e.kind === 'detection') {
            buttons.push(barButton('Descartar', 'Descartar ' + name, () => setLabel(e, null),
                { className: e.label === null ? 'btn-secondary' : 'btn-outline-danger', pressed: e.label === null }));
        } else if (e.kind === 'candidate') {
            buttons.push(barButton('Ignorar', 'Ignorar ' + name + ' (no se cuenta)', () => setLabel(e, null),
                { className: e.label === null ? 'btn-secondary' : 'btn-outline-secondary', pressed: e.label === null }));
        } else {
            buttons.push(barButton('Quitar', 'Quitar ' + name, () => {
                elements.delete(e.key);
                itemErrors.delete(e.key);
                selected = null;
                bar.classList.add('d-none');
                changed();
            }, { className: 'btn-outline-danger' }));
        }
        buttons.push(barButton('Deshacer', 'Deshacer el último cambio de ' + name, () => {
            e.label = e.history.pop();
            itemErrors.delete(e.key);
            changed();
        }, { disabled: e.history.length === 0 }));
        buttons.push(barButton('Cerrar', 'Cerrar la barra', closeBar, { className: 'btn-outline-dark' }));

        bar.replaceChildren(...[
            barNotice ? el('div', { className: 'small alert alert-warning py-1 px-2 mb-1', role: 'status', textContent: barNotice }) : null,
            el('div', { className: 'small fw-bold mb-1', textContent: title }),
            state ? el('div', { className: 'small text-muted mb-1', textContent: state }) : null,
            itemErrors.has(e.key) ? el('div', { className: 'small text-danger mb-1', role: 'alert', textContent: itemErrors.get(e.key) }) : null,
            el('div', { className: 'd-flex flex-wrap gap-1' }, ...buttons),
        ].filter(Boolean));
        bar.classList.remove('d-none');
        positionBar();
    }

    // La barra va bajo el elemento (o sobre él si no cabe), dentro del visor
    function positionBar() {
        const e = selected ? elements.get(selected) : null;
        if (!e || bar.classList.contains('d-none')) return;

        const [x1, y1, x2, y2] = e.kind === 'point' ? [e.x, e.y, e.x, e.y] : e.box;
        const topLeft = viewer.toScreen(x1, y1);
        const bottomRight = viewer.toScreen(x2, y2);
        const gap = e.kind === 'point' ? 12 : 6;
        const maxLeft = container.clientWidth - bar.offsetWidth - 4;
        let top = bottomRight.top + gap;
        if (top + bar.offsetHeight > container.clientHeight) top = topLeft.top - bar.offsetHeight - gap;
        bar.style.left = Math.max(4, Math.min(maxLeft, topLeft.left)) + 'px';
        bar.style.top = Math.max(4, Math.min(container.clientHeight - bar.offsetHeight - 4, top)) + 'px';
    }

    viewer.onChange(positionBar);

    // Un clic fuera de la barra, de la imagen y de sus herramientas (zoom, agregar) la cierra.
    // composedPath: los botones de la barra se reemplazan al pulsarlos y ya no están en el documento.
    const tools = $('an_viewer_tools');
    document.addEventListener('click', (event) => {
        if (selected === null) return;
        const path = event.composedPath();
        if (path.includes(bar) || path.includes(viewer.svg) || (tools && path.includes(tools))) return;
        closeBar();
    });

    // ===== Agregar individuos =====

    const addButton = $('an_add');
    const addClassButtons = Array.from(document.querySelectorAll('.js-add-class'));
    let addClass = data.classes.includes(data.larvaClass) ? data.larvaClass : data.classes[0];
    try {
        const remembered = window.localStorage.getItem(ADD_CLASS_KEY);
        if (data.classes.includes(remembered)) addClass = remembered;
    } catch (error) { /* sin almacenamiento local: se usa la clase por defecto */ }

    function renderAddMode() {
        if (!addButton) return;
        addButton.setAttribute('aria-pressed', adding ? 'true' : 'false');
        addButton.classList.toggle('active', adding);
        container.classList.toggle('is-adding', adding);
        addClassButtons.forEach((button) => {
            const pressed = button.dataset.label === addClass;
            button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
            button.classList.toggle('active', pressed);
        });
    }

    if (addButton) {
        addButton.addEventListener('click', () => {
            adding = !adding;
            renderAddMode();
        });
        addClassButtons.forEach((button) => button.addEventListener('click', () => {
            addClass = button.dataset.label;
            try { window.localStorage.setItem(ADD_CLASS_KEY, addClass); } catch (error) { /* se recuerda solo en esta página */ }
            renderAddMode();
        }));
    }

    // ===== Contadores «IA frente a revisado» =====

    function percent(counts) {
        return counts.larva === null || !counts.total ? '—' : number(Math.round(counts.larva / counts.total * 10000) / 100, 2) + ' %';
    }

    function renderCounters() {
        const shown = dirty() ? liveCounts() : savedCounts;
        const ai = data.ai;
        const set = (id, aiValue, value) => {
            const cell = $(id);
            if (!cell) return;
            cell.textContent = value;
            cell.classList.toggle('fw-bold', value !== aiValue);
            cell.classList.toggle('text-primary', value !== aiValue);
        };
        set('rv_larva', String(ai.larva), String(shown.larva));
        set('rv_total', String(ai.total), String(shown.total));
        set('rv_percent', percent(ai), percent(shown));
        const count = $('rv_decisions');
        if (count) count.textContent = decisions().length;
    }

    // ===== Guardar =====

    const reason = $('rv_reason');
    const saveButton = $('rv_save');
    const noChangeButton = $('rv_nochange');
    const message = $('rv_message');
    const errorList = $('rv_errors');
    let busy = false;

    function showMessage(color, text) {
        if (!message) return;
        message.className = 'alert alert-' + color + ' py-2 small mt-2';
        message.textContent = text;
        message.classList.toggle('d-none', !text);
    }

    function reasonError(text) {
        reason.classList.toggle('is-invalid', !!text);
        $('rv_reason_error').textContent = text || '';
    }

    function renderSave() {
        if (!saveButton) return;
        const count = decisions().length;
        $('rv_reason_count').textContent = reason.value.length + ' / 1000';
        saveButton.disabled = busy || !editable || count === 0 || !dirty();
        noChangeButton.disabled = busy || !editable || count > 0;
        $('rv_dirty').classList.toggle('d-none', !dirty());
    }

    function renderErrors() {
        if (!errorList) return;
        errorList.replaceChildren(...Array.from(itemErrors.entries()).map(([key, text]) => {
            const e = elements.get(key);
            const name = !e ? 'Decisión' : (e.kind === 'point' ? 'Individuo agregado' : (e.kind === 'candidate' ? 'Candidata #' : 'Detección #') + (e.id || ''));
            const show = el('button', { type: 'button', className: 'btn btn-link btn-sm p-0 ms-1', textContent: 'Mostrar', 'aria-label': 'Mostrar ' + name });
            show.addEventListener('click', () => { if (elements.has(key)) select(key); });

            return el('li', {}, el('strong', { textContent: name + ': ' }), text, elements.has(key) ? show : null);
        }));
        errorList.classList.toggle('d-none', itemErrors.size === 0);
    }

    function changed() {
        draw();
        renderBar();
        renderCounters();
        renderSave();
        renderErrors();
    }

    async function save(noChanges) {
        if (busy || !editable) return;
        const sent = noChanges ? [] : decisions();
        const text = reason.value.trim();
        if (sent.length > 0 && text.length < 5) {
            reasonError('El motivo es obligatorio cuando la revisión tiene decisiones (mínimo 5 caracteres).');
            reason.focus();
            return;
        }

        busy = true;
        reasonError(null);
        itemErrors.clear();
        showMessage('info', 'Guardando la revisión…');
        renderSave();

        let response = null;
        let body = null;
        try {
            response = await fetch(data.reviewUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ reason: text || null, items: sent.map((d) => d.item) }),
            });
            body = await response.json().catch(() => null);
        } catch (error) {
            response = null;
        }
        busy = false;

        if (response && response.status === 201 && body && body.review) {
            saved(body);
        } else if (response && response.status === 422 && body && body.errors) {
            Object.entries(body.errors).forEach(([field, messages]) => {
                const match = /^items\.(\d+)\./.exec(field);
                if (match && sent[Number(match[1])]) itemErrors.set(sent[Number(match[1])].key, messages.join(' '));
                else if (field === 'reason') reasonError(messages.join(' '));
                else itemErrors.set('general-' + field, messages.join(' '));
            });
            showMessage('danger', 'No se guardó la revisión: corrige lo indicado.');
            changed();
        } else if (response && (response.status === 403 || response.status === 409)) {
            readOnly((body && body.message) || 'Sin permiso para modificar este bioensayo.');
        } else {
            showMessage('danger', response ? 'Error del servidor (HTTP ' + response.status + '). La revisión no se guardó.' : 'No hubo respuesta del servidor. La revisión no se guardó.');
            renderSave();
        }
    }

    function saved(body) {
        load(body.review.items);
        savedSignature = signature();
        savedCounts = { larva: body.review.reviewed.larva, total: body.review.reviewed.total };
        reviews.unshift(body.review);
        reason.value = '';
        selected = null;
        bar.classList.add('d-none');
        showMessage('success', body.message);
        changed();
        renderHistory();
    }

    // 403 o 409: la foto ya no se puede revisar desde esta página
    function readOnly(text) {
        editable = false;
        adding = false;
        selected = null;
        bar.classList.add('d-none');
        renderAddMode();
        document.querySelectorAll('.js-review-edit').forEach((node) => node.classList.add('d-none'));
        showMessage('warning', text + ' La página queda en solo lectura.');
        changed();
    }

    if (saveButton) {
        saveButton.addEventListener('click', () => save(false));
        noChangeButton.addEventListener('click', () => save(true));
        reason.addEventListener('input', () => { reasonError(null); renderSave(); });
    }

    window.addEventListener('beforeunload', (event) => {
        if (!dirty()) return;
        event.preventDefault();
        event.returnValue = '';
    });

    // ===== Historial =====

    const reviews = data.reviews.slice();
    const historyList = $('rv_history');

    function renderHistory() {
        if (!historyList) return;
        $('rv_history_empty').classList.toggle('d-none', reviews.length > 0);
        historyList.replaceChildren(...reviews.map((review, index) => el('li', { className: 'list-group-item small' },
            el('div', { className: 'd-flex justify-content-between gap-2' },
                el('span', { className: 'fw-bold', textContent: review.reviewed_at + ' · ' + (review.reviewer || '—') }),
                index === 0 ? el('span', { className: 'badge bg-success', textContent: 'Vigente' }) : null),
            el('div', { textContent: (review.larva !== null ? 'Larva/Total: ' + review.larva + ' / ' + review.total : 'Total: ' + review.total) + ' · ' + changesText(review.changes) }),
            el('div', { className: 'text-muted', textContent: review.reason ? 'Motivo: ' + review.reason : 'Sin motivo' }),
        )));
    }

    renderAddMode();
    renderHistory();
    changed();
})();
