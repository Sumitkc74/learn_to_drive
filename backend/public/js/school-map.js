(() => {
    const directory = document.querySelector('[data-school-directory]');
    const container = document.getElementById('school-map');
    if (!directory || !container) return;

    const panel = document.getElementById('school-map-panel');
    const status = document.getElementById('school-map-status');
    const alert = document.getElementById('school-map-alert');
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
    // Total failure: hide the broken map and its toggle, but keep a
    // plain-English note visible above the (still usable) list. The
    // note lives outside the panel, so hiding the panel cannot hide it.
    const mapFailed = () => {
        showMap(false);
        toggle.hidden = true;
        if (alert) alert.hidden = false;
    };
    toggle.hidden = false;
    toggle.addEventListener('click', () => showMap(panel.hidden));
    showMap(Boolean(window.L) && !window.matchMedia('(max-width: 700px)').matches);
    if (!window.L) {
        mapFailed();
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
    const osmAttribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
    const addTiles = (url, attribution) => L.tileLayer(url, {
        maxZoom: 19,
        subdomains: 'abcd',
        attribution
    }).on('tileload', () => { tileErrors = 0; })
      .on('tileerror', () => {
        // A few failed tiles do not mean the map is broken; only a
        // run of failures with no successful tile in between does.
        if (++tileErrors < 6) return;
        status.textContent = fallback;
        if (!fellBack) {
            fellBack = true;
            tileErrors = 0;
            map.removeLayer(tiles);
            tiles = addTiles('https://tile.openstreetmap.org/{z}/{x}/{y}.png', osmAttribution);
            return;
        }
        mapFailed();
    }).addTo(map);
    let tiles = addTiles('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png',
        osmAttribution + ' &copy; <a href="https://carto.com/attributions">CARTO</a>');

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
