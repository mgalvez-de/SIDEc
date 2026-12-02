/**
 * Visor de imágenes con zoom y desplazamiento (detalle del análisis de imagen, planillas de Arbacia).
 *
 * La fotografía va como <image> dentro de un SVG cuyo sistema de coordenadas es el de la imagen original
 * (píxeles). El zoom y el desplazamiento cambian solo el viewBox, así que la foto, los polígonos y los puntos
 * que se dibujen en la capa quedan siempre alineados, a cualquier aumento.
 *
 * - Rueda del mouse sobre la imagen: acerca o aleja hacia el cursor. Fuera de la imagen la página se
 *   desplaza normalmente, y sobre la imagen ya ajustada, la rueda hacia abajo también desplaza la página.
 * - Arrastrar: desplaza. Un clic sin arrastre llama a onClick con el elemento [data-key] bajo el cursor
 *   (o null) y el punto en píxeles de la imagen.
 * - Botones «+», «−» y «Ajustar» (los entrega la página).
 * - Tooltip: tooltip(key) devuelve las líneas de texto del elemento bajo el cursor (o null).
 * Los círculos con data-screen-r mantienen ese radio en pantalla (px) a cualquier aumento.
 * No hay atajos de teclado.
 */
window.AnalysisViewer = (function () {
    const NS = 'http://www.w3.org/2000/svg';
    const MAX_SCALE = 16;   // aumento máximo sobre la imagen ajustada
    const STEP = 1.25;      // factor de cada paso de zoom
    const DRAG = 4;         // px que separan un clic de un arrastre

    // Color estable por clase (misma clase => mismo color en todas las páginas). Recibe la clase interna
    // (ej. 'otro'), no el nombre que se muestra, para que el color no dependa de config larvas_api.class_labels.
    function colorFor(label) {
        let hash = 0;
        for (const char of String(label)) hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
        return 'hsl(' + (hash % 360) + ', 80%, 45%)';
    }

    function create(container, options) {
        const width = options.width;
        const height = options.height;
        const tooltipEl = container.querySelector('.analysis-tooltip');
        const listeners = [];

        container.style.aspectRatio = width + ' / ' + height;

        const svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.setAttribute('class', 'analysis-svg');
        const image = document.createElementNS(NS, 'image');
        image.setAttribute('href', options.imageUrl);
        image.setAttribute('width', width);
        image.setAttribute('height', height);
        image.setAttribute('preserveAspectRatio', 'none');
        const layer = document.createElementNS(NS, 'g');
        svg.append(image, layer);
        container.prepend(svg);

        let view = { x: 0, y: 0, w: width, h: height };

        // Píxeles de la imagen por píxel de pantalla con el aumento actual
        function pixel() {
            const box = svg.getBoundingClientRect();
            return box.width > 0 ? view.w / box.width : 1;
        }

        function apply() {
            svg.setAttribute('viewBox', [view.x, view.y, view.w, view.h].join(' '));
            const px = pixel();
            layer.querySelectorAll('[data-screen-r]').forEach(function (circle) {
                circle.setAttribute('r', Number(circle.dataset.screenR) * px);
            });
            if (options.level) options.level.textContent = Math.round(width / view.w * 100) + ' %';
            container.classList.toggle('is-zoomed', view.w < width);
            listeners.forEach(function (listener) { listener(); });
        }

        // Ancho visible entre la imagen completa y MAX_SCALE, sin salirse de la imagen
        function setView(w, x, y) {
            w = Math.min(width, Math.max(width / MAX_SCALE, w));
            const h = w * height / width;
            view = {
                w: w, h: h,
                x: Math.min(width - w, Math.max(0, x)),
                y: Math.min(height - h, Math.max(0, y)),
            };
            apply();
        }

        function toImage(clientX, clientY) {
            const box = svg.getBoundingClientRect();
            return {
                x: view.x + (clientX - box.left) / box.width * view.w,
                y: view.y + (clientY - box.top) / box.height * view.h,
            };
        }

        // Punto de la imagen → px dentro del contenedor
        function toScreen(x, y) {
            const box = svg.getBoundingClientRect();
            return { left: (x - view.x) / view.w * box.width, top: (y - view.y) / view.h * box.height };
        }

        // Acerca (factor > 1) o aleja manteniendo fijo el punto de la imagen bajo (clientX, clientY)
        function zoomAt(factor, clientX, clientY) {
            const box = svg.getBoundingClientRect();
            const p = toImage(clientX, clientY);
            const fx = (clientX - box.left) / box.width;
            const fy = (clientY - box.top) / box.height;
            const w = Math.min(width, Math.max(width / MAX_SCALE, view.w / factor));
            setView(w, p.x - fx * w, p.y - fy * w * height / width);
        }

        function zoomCenter(factor) {
            const box = svg.getBoundingClientRect();
            zoomAt(factor, box.left + box.width / 2, box.top + box.height / 2);
        }

        svg.addEventListener('wheel', function (event) {
            const zoomIn = event.deltaY < 0;
            if (!zoomIn && view.w >= width) return; // ya ajustada: la rueda desplaza la página
            event.preventDefault();
            zoomAt(zoomIn ? STEP : 1 / STEP, event.clientX, event.clientY);
        }, { passive: false });

        // Arrastrar desplaza; soltar sin haber movido es un clic
        let drag = null;
        svg.addEventListener('pointerdown', function (event) {
            if (event.button !== 0) return;
            drag = { x: event.clientX, y: event.clientY, view: view, moved: false, target: event.target };
            try { svg.setPointerCapture(event.pointerId); } catch (error) { /* puntero sintético */ }
        });
        svg.addEventListener('pointermove', function (event) {
            if (!drag) {
                showTooltip(event);
                return;
            }
            const dx = event.clientX - drag.x;
            const dy = event.clientY - drag.y;
            if (!drag.moved && Math.hypot(dx, dy) < DRAG) return;
            drag.moved = true;
            hideTooltip();
            container.classList.add('is-dragging');
            const scale = drag.view.w / svg.getBoundingClientRect().width;
            setView(drag.view.w, drag.view.x - dx * scale, drag.view.y - dy * scale);
        });
        svg.addEventListener('pointerup', function (event) {
            if (!drag) return;
            const clicked = !drag.moved;
            const target = drag.target;
            drag = null;
            container.classList.remove('is-dragging');
            if (clicked && options.onClick) {
                const shape = target.closest ? target.closest('[data-key]') : null;
                options.onClick(shape ? shape.dataset.key : null, toImage(event.clientX, event.clientY));
            }
        });
        svg.addEventListener('pointercancel', function () {
            drag = null;
            container.classList.remove('is-dragging');
        });
        svg.addEventListener('pointerleave', hideTooltip);

        function showTooltip(event) {
            if (!tooltipEl || !options.tooltip) return;
            const shape = event.target.closest ? event.target.closest('[data-key]') : null;
            const lines = shape ? options.tooltip(shape.dataset.key) : null;
            if (!lines) {
                hideTooltip();
                return;
            }
            tooltipEl.replaceChildren();
            lines.forEach(function (line, index) {
                const div = document.createElement('div');
                if (index === 0) div.className = 'fw-bold';
                div.textContent = line;
                tooltipEl.append(div);
            });
            tooltipEl.classList.remove('d-none');

            const box = container.getBoundingClientRect();
            let left = event.clientX - box.left + 14;
            let top = event.clientY - box.top + 14;
            if (left + tooltipEl.offsetWidth > box.width) left = event.clientX - box.left - tooltipEl.offsetWidth - 14;
            if (top + tooltipEl.offsetHeight > box.height) top = event.clientY - box.top - tooltipEl.offsetHeight - 14;
            tooltipEl.style.left = Math.max(0, left) + 'px';
            tooltipEl.style.top = Math.max(0, top) + 'px';
        }

        function hideTooltip() {
            if (tooltipEl) tooltipEl.classList.add('d-none');
        }

        if (options.zoomIn) options.zoomIn.addEventListener('click', function () { zoomCenter(STEP); });
        if (options.zoomOut) options.zoomOut.addEventListener('click', function () { zoomCenter(1 / STEP); });
        if (options.fit) options.fit.addEventListener('click', function () { setView(width, 0, 0); });
        window.addEventListener('resize', apply);

        apply();

        return {
            svg: svg,
            layer: layer,
            toScreen: toScreen,
            refresh: apply,
            onChange: function (listener) { listeners.push(listener); },
        };
    }

    return { create: create, colorFor: colorFor };
})();
