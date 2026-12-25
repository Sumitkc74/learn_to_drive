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
    if (!panel || !status || !toggle) return;
    toggle.hidden = false;
    toggle.addEventListener('click', () => showMap(panel.hidden));
    showMap(Boolean(window.L) && !window.matchMedia('(max-width: 700px)').matches);
    if (!window.L) {
        toggle.hidden = true;
        return;
    }

    map = L.map(container, {scrollWheelZoom: false}).setView([28.3949, 84.1240], 7);
    const fallback = status.textContent;
    // CARTO basemaps (OSM data) — tile.openstreetmap.org blocks some
    // browsing environments with 403 tiles. If tiles still fail, hide
    // the broken map and keep the school list usable.
    // No API key is required for CARTO basemaps. If its tiles fail
    // (blocked network, provider error), fall back once to plain
    // OpenStreetMap tiles; if those fail too, hide the map and keep
    // the school list usable.
    let tileErrors = 0;
    let fellBack = false;
    const addTiles = url => L.tileLayer(url, {
        maxZoom: 19,
        subdomains: 'abcd',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors &copy; <a href="https://carto.com/attributions">CARTO</a>'
    }).on('tileerror', () => {
        status.textContent = fallback;
        if (++tileErrors < 6) return;
        if (!fellBack) {
            fellBack = true;
            tileErrors = 0;
            map.removeLayer(tiles);
            tiles = addTiles('https://tile.openstreetmap.org/{z}/{x}/{y}.png');
            return;
        }
        showMap(false);
    }).addTo(map);
    let tiles = addTiles('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png');

    const points = [];
    directory.querySelectorAll('[data-school-marker][data-lat][data-lng]').forEach(card => {
        const point = [Number(card.dataset.lat), Number(card.dataset.lng)];
        if (!point.every(Number.isFinite) || Math.abs(point[0]) > 90 || Math.abs(point[1]) > 180) return;
        const name = card.querySelector('[data-school-name]')?.textContent || '';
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
