(() => {
    const directory = document.querySelector('[data-school-directory]');
    const container = document.getElementById('school-map');
    if (!directory || !container) return;

    const panel = document.getElementById('school-map-panel');
    const status = document.getElementById('school-map-status');
    const alert = document.getElementById('school-map-alert');
    const loading = document.getElementById('school-map-loading');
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
        if (loading) loading.hidden = true;
        panel.removeAttribute('aria-busy');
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
    // Map tiles: OpenStreetMap Germany server first, Esri World
    // Street Map as fallback. Do not use CARTO basemaps (returns
    // HTTP 200 with an "API KEY REQUIRED" image, so tileerror never
    // fires) or the main OSM tile host (returns a 403 blocked image
    // in the browser) — both look like successful tiles to Leaflet.
    // If a run of tiles fails (blocked network, provider error),
    // fall back once to Esri; if those fail too, hide the broken
    // map and keep the school list usable.
    let tileErrors = 0;
    let fellBack = false;
    let layerLoaded = false;
    let watchdog;
    const points = [];
    const osmAttribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
    const esriAttribution = 'Tiles &copy; Esri &mdash; Source: Esri, DeLorme, NAVTEQ, USGS, Intermap, iPC, NRCAN, Esri Japan, METI, Esri China (Hong Kong), Esri (Thailand), TomTom, 2012';
    // Tiles can also hang without ever erroring (blocked or stalled
    // network): no tileload, no tileerror, just a grey box with
    // markers — exactly what the demo screenshot captured. The
    // watchdog treats "no tile painted in 10s while visible" the
    // same as a run of tile errors: fall back once, then hide.
    const failover = () => {
        clearTimeout(watchdog);
        status.textContent = fallback;
        if (!fellBack) {
            fellBack = true;
            tileErrors = 0;
            map.removeLayer(tiles);
            tiles = addTiles('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', esriAttribution);
            return;
        }
        mapFailed();
    };
    const armWatchdog = () => {
        clearTimeout(watchdog);
        watchdog = setTimeout(() => {
            if (layerLoaded) return;
            // Hidden on small screens until tapped open: tiles may
            // not paint at zero size, so only count visible time.
            if (panel.hidden) { armWatchdog(); return; }
            failover();
        }, 10000);
    };
    const addTiles = (url, attribution) => {
        layerLoaded = false;
        armWatchdog();
        return L.tileLayer(url, {
            maxZoom: 19,
            subdomains: 'abcd',
            attribution
        }).on('tileload', () => {
            tileErrors = 0;
            if (!layerLoaded) {
                layerLoaded = true;
                clearTimeout(watchdog);
                if (loading) loading.hidden = true;
                panel.removeAttribute('aria-busy');
                // Only claim the map is ready once a tile has
                // actually painted; until then the status line
                // keeps the plain fallback wording.
                status.textContent = points.length ? status.dataset.ready : status.dataset.empty;
            }
        }).on('tileerror', () => {
            // A few failed tiles do not mean the map is broken; only a
            // run of failures with no successful tile in between does.
            if (++tileErrors < 6) return;
            failover();
        }).addTo(map);
    };
    panel.setAttribute('aria-busy', 'true');
    let tiles = addTiles('https://tile.openstreetmap.de/{z}/{x}/{y}.png', osmAttribution);
    directory.querySelectorAll('[data-school-marker][data-lat][data-lng]').forEach(card => {
        const point = [Number(card.dataset.lat), Number(card.dataset.lng)];
        if (!point.every(Number.isFinite) || Math.abs(point[0]) > 90 || Math.abs(point[1]) > 180) return;
        const name = card.querySelector('[data-school-name]')?.textContent || '';
        const icon = L.divIcon({className: 'school-marker', html: '<svg viewBox="0 0 24 32" width="24" height="32" aria-hidden="true"><path d="M12 31C12 31 2 19.5 2 11a10 10 0 1 1 20 0C22 19.5 12 31 12 31z" fill="var(--accent)" stroke="#292929" stroke-width="2"/><circle cx="12" cy="11" r="3.5" fill="#292929"/></svg>', iconSize: [24, 32], iconAnchor: [12, 32]});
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
    // Container height is viewport-based; re-measure once late
    // assets settle so tiles cover the whole panel, not part of it.
    window.addEventListener('load', () => { if (!panel.hidden) map.invalidateSize(); });
})();
