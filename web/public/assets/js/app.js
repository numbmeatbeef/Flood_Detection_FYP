/* Flood Risk Monitor - small progressive enhancements.
   Charts and maps read their data from <script type="application/json"> blocks written by PHP. */
(function () {
    'use strict';

    const readJson = (id) => {
        const el = document.getElementById(id);
        return el ? JSON.parse(el.textContent) : null;
    };

    // ------------------------------------------------------------------ forms
    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
        });
    });

    // long-running admin tasks: show progress and prevent double submits
    document.querySelectorAll('form[data-busy]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            const button = form.querySelector('button[type=submit]');
            if (button) {
                button.disabled = true;
                button.textContent = form.dataset.busy;
            }
        });
    });

    // ------------------------------------------------------------------ charts
    if (window.Chart) {
        Chart.defaults.font.family = '"Public Sans", system-ui, sans-serif';
        Chart.defaults.color = '#4B5E78';
        Chart.defaults.borderColor = '#E8EFF7';
        Chart.defaults.plugins.legend.labels.boxWidth = 12;
        Chart.defaults.maintainAspectRatio = false;

        document.querySelectorAll('canvas[data-chart]').forEach((canvas) => {
            const config = readJson(canvas.dataset.chart);
            if (config) new Chart(canvas, config);
        });
    }

    // ------------------------------------------------------------------ map
    const colours = ['#2E7D4F', '#E3B505', '#E06C00', '#C62828'];
    const names = ['Normal', 'Alert', 'Warning', 'Danger'];

    document.querySelectorAll('[data-map]').forEach((el) => {
        if (!window.L) {
            el.textContent = 'The map could not load (it needs an internet connection).';
            return;
        }
        const stations = (readJson(el.dataset.map) || []).filter((s) => s.lat !== null && s.lng !== null);
        const map = L.map(el, { scrollWheelZoom: false });
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 18,
            // the site-wide Referrer-Policy is same-origin; OSM tiles require a Referer
            referrerPolicy: 'strict-origin-when-cross-origin',
            attribution: '&copy; OpenStreetMap contributors',
        }).addTo(map);

        const bounds = [];
        stations.forEach((s) => {
            const level = s.predicted !== null ? s.predicted : s.current;
            const marker = L.circleMarker([s.lat, s.lng], {
                radius: level >= 2 ? 11 : 8,
                color: '#0B2545',
                weight: 1.5,
                fillColor: level === null ? '#9AA7AF' : colours[level],
                fillOpacity: 0.95,
            }).addTo(map);

            const box = document.createElement('div');
            box.className = 'map-popup';
            const title = document.createElement('h4');
            title.textContent = s.name;
            const now = document.createElement('div');
            now.textContent = 'Now: ' + (s.level !== null ? s.level.toFixed(2) + ' m, ' : '') + (s.current !== null ? names[s.current] : 'no data');
            const next = document.createElement('div');
            next.textContent = 'In 6 hours: ' + (s.predicted !== null ? names[s.predicted] : 'not predicted yet');
            const link = document.createElement('a');
            link.href = s.url;
            link.textContent = 'Open station';
            box.append(title, now, next, link);
            marker.bindPopup(box);
            bounds.push([s.lat, s.lng]);
        });
        if (bounds.length) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 9 });
        else map.setView([4.2, 102.0], 6);
    });
})();
