(() => {
    const directory = document.querySelector('[data-school-directory]');
    const container = document.getElementById('school-map');
    if (!directory || !container) return;

    const panel = document.getElementById('school-map-panel');
    const status = document.getElementById('school-map-status');
    const toggle = directory.querySelector('[data-map-toggle]');
    let map;
    const showMap = visible => {
        panel.hidden = !visible;
        directory.classList.toggle('school-grid-view', !visible);
        directory.classList.toggle('school-map-open', visible);
        toggle.textContent = visible ? toggle.dataset.hide : toggle.dataset.show;
        toggle.setAttribute('aria-expanded', String(visible));
        if (visible && map) map.invalidateSize();
    };
    toggle.hidden = false;
    toggle.addEventListener('click', () => showMap(panel.hidden));
    showMap(Boolean(window.L) && !window.matchMedia('(max-width: 700px)').matches);
    if (!window.L) {
        toggle.hidden = true;
        return;
    }

    map = L.map(container, {scrollWheelZoom: false}).setView([28.3949, 84.1240], 7);
    const fallback = status.textContent;
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).on('tileerror', () => { status.textContent = fallback; }).addTo(map);

    const points = [];
    directory.querySelectorAll('[data-school-marker][data-lat][data-lng]').forEach(card => {
        const point = [Number(card.dataset.lat), Number(card.dataset.lng)];
        if (!point.every(Number.isFinite) || Math.abs(point[0]) > 90 || Math.abs(point[1]) > 180) return;
        const name = card.querySelector('[data-school-name]').textContent;
        const icon = L.divIcon({className: 'school-marker', html: '<span></span>', iconSize: [28, 28]});
        L.marker(point, {title: name, alt: name, icon}).addTo(map)
            .on('click', () => window.openSchoolDialog?.(card.dataset.schoolId));
        points.push(point);
    });

    const fit = () => {
        map.invalidateSize();
        if (points.length) map.fitBounds(points, {padding: [35, 35], maxZoom: 15});
    };
    if (!panel.hidden) fit();
    toggle.addEventListener('click', () => { if (!panel.hidden) fit(); });
    status.textContent = points.length ? status.dataset.ready : status.dataset.empty;
})();
