/*
 * Basemap sourcing shared by every Atutu Leaflet surface — the web shell and
 * the admin/agent Blade screens. Keeping the failover list here means one
 * blocked tile host degrades to the next source instead of painting 403 tiles
 * across every map in the product.
 *
 * Both entries are OpenStreetMap data: the volunteer root server and a CDN
 * mirror of the same planet. A commercial host is never shipped here as a
 * last resort — its licence has to be bought for the deployment that uses it,
 * so it arrives through Admin > Maps instead, where the operator who holds
 * that licence types it in.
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
     * A blocked host does not answer with an error: tile.openstreetmap.org
     * replies 200 + image/png and ships its "Access blocked" picture, and the
     * CARTO mirror does the same with its own. Leaflet's tileerror therefore
     * never fires, and the x-blocked header that would settle it is not
     * CORS-exposed, so a page cannot read it. What a page can see is the
     * picture: placeholder artwork is a flat graphic (measured 16-23 distinct
     * colours), while any real tile of any city or ocean carries hundreds
     * (measured 267-490). Two cells are fetched because a host that answers
     * every coordinate with one identical PNG is also not rendering a map.
     */
    const PROBE_CELLS = [
        [15, 25134, 14822],
        [5, 12, 20],
    ];

    // Anything below this is a graphic with a handful of flat fills, not a map.
    const LIVE_TILE_COLORS = 60;

    const VERDICTS = 'atutu.map.basemap.verdicts';
    // Short enough that a host throttled mid-session is noticed on the next map
    // rather than after a tab reload, long enough that opening five maps in a
    // row costs one probe chain instead of five.
    const PROBE_TTL = 60 * 1000;

    const cellUrl = (template, [z, x, y]) => template
        .replace('{z}', String(z))
        .replace('{x}', String(x))
        .replace('{y}', String(y))
        .replace('{r}', '');

    const stored = () => {
        try {
            const saved = JSON.parse(sessionStorage.getItem(VERDICTS) || '{}');
            return saved.t > Date.now() - PROBE_TTL ? saved : {};
        } catch {
            return {};
        }
    };

    const remember = (verdicts) => {
        try {
            sessionStorage.setItem(VERDICTS, JSON.stringify({ ...verdicts, t: Date.now() }));
        } catch {
            // A private-mode session simply re-probes on the next map.
        }
    };

    const sameBytes = (a, b) => {
        if (a.byteLength !== b.byteLength) return false;
        const left = new Uint8Array(a);
        const right = new Uint8Array(b);
        for (let i = 0; i < left.length; i += 97) {
            if (left[i] !== right[i]) return false;
        }
        return true;
    };

    const distinctColours = (data) => {
        const seen = new Set();
        for (let i = 0; i < data.length; i += 16) {
            seen.add((data[i] << 16) | (data[i + 1] << 8) | data[i + 2]);
        }
        return seen.size;
    };

    async function colourCount(buffer, type) {
        const bitmap = await createImageBitmap(new Blob([buffer], { type }));
        const canvas = document.createElement('canvas');
        canvas.width = bitmap.width;
        canvas.height = bitmap.height;

        const ctx = canvas.getContext('2d');
        ctx.drawImage(bitmap, 0, 0);
        const { data } = ctx.getImageData(0, 0, canvas.width, canvas.height);
        bitmap.close?.();

        return distinctColours(data);
    }

    /*
     * A throttled host does not answer the way a blocked one does: it refuses
     * `fetch` with a CORS-less error while the identical tile still paints as an
     * <img> — measured directly, opentopomap probed false twice in the seconds
     * after all 15 of its tiles had loaded. Leaflet paints tiles with <img> too,
     * so a source that fails only the fetch half of the probe still renders a
     * map, and calling it dead is what turned a working pair into "No tile source
     * answered". The fallback asks what a browser can see, in the order the
     * network answers it: readable pixels first, and only as a last resort
     * whether the tile painted at all.
     */
    const IMAGE_BUDGET = 8000;
    // A throttle burst normally clears within a second, and a host that answers
    // again can be judged on its artwork instead of on whether it likes fetch.
    const FETCH_RETRY_WAIT = 600;

    const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    const loadImage = (url, cors, budget) => new Promise((resolve, reject) => {
        const image = new Image();
        const timer = setTimeout(() => {
            image.src = '';
            reject(new Error('tile-timeout'));
        }, budget);

        image.onload = () => {
            clearTimeout(timer);
            resolve(image);
        };
        image.onerror = () => {
            clearTimeout(timer);
            reject(new Error('tile-not-painted'));
        };
        if (cors) image.crossOrigin = 'anonymous';
        image.src = url;
    });

    const pixelsOf = (image) => {
        const canvas = document.createElement('canvas');
        canvas.width = image.naturalWidth;
        canvas.height = image.naturalHeight;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(image, 0, 0);
        const { data } = ctx.getImageData(0, 0, canvas.width, canvas.height);
        return { data, colours: distinctColours(data) };
    };

    /*
     * `null` is the one answer a fetch cannot give about a tile source: the host
     * refused the request, which says nothing about whether the browser can
     * still paint the tile.
     */
    async function probeViaFetch(source) {
        const bodies = [];

        for (const cell of PROBE_CELLS) {
            try {
                const response = await fetch(cellUrl(source.url, cell), { mode: 'cors' });
                const type = response.headers.get('content-type') || '';

                if (!response.ok || !type.startsWith('image/')) return false;
                // Readable outside the browser (and to any host that does expose
                // it); cheaper than decoding when it is available.
                if (response.headers.get('x-blocked')) return false;
                bodies.push({ buffer: await response.arrayBuffer(), type });
            } catch {
                return null;
            }
        }

        if (sameBytes(bodies[0].buffer, bodies[1].buffer)) return false;

        try {
            return (await colourCount(bodies[0].buffer, bodies[0].type)) >= LIVE_TILE_COLORS;
        } catch {
            // No canvas readback on this engine: the byte comparison stands alone.
            return true;
        }
    }

    async function probeViaImage(source) {
        const cells = PROBE_CELLS.map((cell) => cellUrl(source.url, cell));
        const deadline = Date.now() + IMAGE_BUDGET;
        const spare = () => deadline - Date.now();

        try {
            // A CORS image carries readable pixels, so the placeholder test still
            // applies and a transient fetch refusal cannot become a live verdict.
            const [first, second] = await Promise.all(
                cells.map((url) => loadImage(url, true, spare()).then(pixelsOf)),
            );
            if (sameBytes(first.data, second.data)) return false;

            return first.colours >= LIVE_TILE_COLORS;
        } catch {
            // The anonymous image was refused: nothing on this page can read the
            // tile, which is the case a byte probe is blind to either way.
        }

        await sleep(FETCH_RETRY_WAIT);
        const answered = await probeViaFetch(source);
        if (answered !== null) return answered;

        if (spare() <= 0) return false;

        /*
         * The last resort is "it paints". A host that serves placeholder artwork
         * behind a CORS-less response cannot be told apart from here, but a
         * source that renders is the map the member sees, so it beats reporting
         * every host dead and leaving a grey canvas with a warning over it.
         */
        try {
            await Promise.all(cells.map((url) => loadImage(url, false, spare())));
            return true;
        } catch {
            return false;
        }
    }

    async function probe(source) {
        const verdict = await probeViaFetch(source);

        return verdict === null ? probeViaImage(source) : verdict;
    }

    const key = (source) => String(source.url).split('{z}')[0];

    /*
     * Admin > Maps. The operator's own pair is tried before the built-in list,
     * and the list stays behind it: a licensed host that is temporarily down,
     * or a URL typed with a typo that only shows up at request time, must
     * degrade to OpenStreetMap rather than leave a grey canvas.
     */
    let OPERATOR = [];
    const LIVE = new Set();

    const entry = (url, attribution, maxZoom) => (url ? {
        url: String(url),
        attribution: attribution || '',
        maxZoom: Number(maxZoom) || MAP_BASEMAPS[0].maxZoom,
    } : null);

    const fingerprint = (sources) => sources.map((source) => source.url).join('|');

    function chainFor(preferred) {
        const wanted = [
            entry(preferred?.url, preferred?.attribution, preferred?.maxZoom),
            entry(preferred?.fallback, preferred?.fallbackAttribution, preferred?.maxZoom),
            ...OPERATOR,
            ...MAP_BASEMAPS,
        ].filter(Boolean);

        const seen = new Set();

        return wanted.filter((source) => {
            if (seen.has(source.url)) return false;
            seen.add(source.url);
            return true;
        });
    }

    function configure(mapConfig = null) {
        const next = [
            entry(mapConfig?.tile_url, mapConfig?.tile_attribution, mapConfig?.max_zoom),
            entry(mapConfig?.tile_fallback_url, mapConfig?.tile_fallback_attribution, mapConfig?.max_zoom),
        ].filter(Boolean);

        if (fingerprint(next) === fingerprint(OPERATOR)) return OPERATOR;

        OPERATOR = next;
        // Maps already on screen were mounted from the old chain, so they are
        // re-sorted instead of keeping tiles from a host just replaced.
        for (const instance of LIVE) instance.refresh();
        return OPERATOR;
    }

    /*
     * A configured source (server meta, or a Blade page's own config) is tried
     * first, then the shared list. `host` gets a `tiles-off` class while tiles
     * are failing, and `onBlocked` runs once every source is exhausted.
     */
    function addBasemap(map, host, preferred = null, onBlocked = null) {
        let sources = chainFor(preferred);
        const verdicts = stored();
        const healthy = sources.filter((source) => verdicts[key(source)] === true);
        const state = {
            index: Math.max(0, sources.indexOf(healthy[0] ?? sources[0])),
            layer: null,
            failures: 0,
            disposed: false,
        };

        const off = (isOff) => {
            if (!host) return;
            host.classList.toggle('tiles-off', isOff);
        };

        const notice = (show) => {
            if (!host) return;
            const existing = host.querySelector('.atutu-map-notice');
            if (existing) existing.remove();
            if (!show) return;
            const note = document.createElement('p');
            note.className = 'atutu-map-notice';
            note.textContent = 'No tile source answered from this network. Routes, pins and live positions below are still accurate.';
            host.append(note);
        };

        const mount = () => {
            if (state.disposed) return;
            const source = sources[state.index];
            state.failures = 0;
            off(false);
            notice(false);
            if (state.layer) map.removeLayer(state.layer);
            state.layer = window.L.tileLayer(source.url, {
                maxZoom: source.maxZoom,
                attribution: source.attribution,
            }).addTo(map);
            // Only a probe marks a source healthy: a blocked host loads its
            // placeholder artwork as a perfectly ordinary image, and trusting
            // tileload here would cache that as a working source for the next map.
            state.layer.on('tileload', () => off(false));
            state.layer.on('tileerror', () => {
                if (++state.failures < 4) return;
                verdicts[key(source)] = false;
                remember(verdicts);
                advance();
            });
        };

        const giveUp = () => {
            off(true);
            notice(true);
            if (state.layer) map.removeLayer(state.layer);
            if (onBlocked) onBlocked();
        };

        const advance = () => {
            if (state.index < sources.length - 1) {
                state.index += 1;
                mount();
                return;
            }
            giveUp();
        };

        mount();

        /*
         * The first paint uses whatever the last probe said was healthy, then one
         * probe chain confirms it. A placeholder host answers 200, so only the
         * picture itself decides — and by the time it does, the tiles already on
         * screen are swapped for a source that renders.
         */
        (async () => {
            for (let i = 0; i < sources.length; i += 1) {
                // A verdict from the last minute is reused; a stale one is not,
                // because a host can start throttling us between two map opens.
                const alive = verdicts[key(sources[i])] ?? await probe(sources[i]);
                if (state.disposed) return;
                verdicts[key(sources[i])] = alive;
                remember(verdicts);
                if (alive) {
                    if (state.index !== i) {
                        state.index = i;
                        mount();
                    }
                    return;
                }
            }
            giveUp();
        })();

        /*
         * Callers that rebuild their tile layer (the radar basemap switcher)
         * need to tear this one down, or a fallback layer mounted by an earlier
         * call keeps painting under the new one.
         */
        const handle = {
            get sources() {
                return sources;
            },
            get index() {
                return state.index;
            },
            refresh() {
                const next = chainFor(preferred);
                if (state.disposed || fingerprint(next) === fingerprint(sources)) return;
                sources = next;
                const usable = sources.findIndex(
                    (source) => verdicts[key(source)] === true,
                );
                state.index = usable < 0 ? 0 : usable;
                mount();
            },
            remove() {
                state.disposed = true;
                LIVE.delete(handle);
                if (state.layer) map.removeLayer(state.layer);
                state.layer = null;
                off(false);
                notice(false);
            },
        };

        LIVE.add(handle);

        return handle;
    }

    window.AtutuMapBasemap = { MAP_BASEMAPS, addBasemap, configure, probe };
})();
