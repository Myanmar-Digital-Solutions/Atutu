/*
 * Basemap sourcing shared by every Atutu Leaflet surface — the web shell and
 * the admin/agent Blade screens. Keeping the failover list here means one
 * blocked tile host degrades to the next source instead of painting 403 tiles
 * across every map in the product.
 */
(function () {
    const MAP_BASEMAPS = [
        {
            url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            attribution: '© OpenStreetMap contributors',
            maxZoom: 19,
        },
        {
            url: 'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png',
            attribution: '© OpenStreetMap contributors © CARTO',
            maxZoom: 19,
        },
    ];

    /*
     * A configured source (server meta, or a Blade page's own config) is tried
     * first, then the shared list. `host` gets a `tiles-off` class while tiles
     * are failing, and `onBlocked` runs once every source is exhausted.
     */
    function addBasemap(map, host, preferred = null, onBlocked = null) {
        const configured = preferred?.url
            ? [{
                url: preferred.url,
                attribution: preferred.attribution || '',
                maxZoom: Number(preferred.maxZoom) || MAP_BASEMAPS[0].maxZoom,
            }]
            : [];
        const sources = [...configured, ...MAP_BASEMAPS.filter(
            (source) => source.url !== preferred?.url,
        )];
        const state = { index: 0, layer: null, failures: 0 };

        const off = (isOff) => {
            if (!host) return;
            host.classList.toggle('tiles-off', isOff);
        };

        const add = () => {
            const source = sources[state.index];
            state.failures = 0;
            off(false);
            if (state.layer) map.removeLayer(state.layer);
            state.layer = window.L.tileLayer(source.url, {
                maxZoom: source.maxZoom,
                attribution: source.attribution,
            }).addTo(map);
            state.layer.on('tileload', () => off(false));
            state.layer.on('tileerror', () => {
                if (++state.failures < 4) return;
                if (state.index < sources.length - 1) {
                    state.index += 1;
                    add();
                    return;
                }
                off(true);
                if (onBlocked) onBlocked();
            });
        };

        add();
    }

    window.AtutuMapBasemap = { MAP_BASEMAPS, addBasemap };
})();
