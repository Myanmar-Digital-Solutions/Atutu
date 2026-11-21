# Myanmar places snapshot (OpenStreetMap)

Real places nationwide for the Mini Apps guide tiles: `townships.json` feeds
`areas`, `places.json` feeds `businesses`. Load with:

```bash
php artisan places:import-yangon --dry-run   # plan only
php artisan places:import-yangon             # write
```

## Licence and attribution

- Data: © OpenStreetMap contributors, [ODbL 1.0](https://www.openstreetmap.org/copyright).
- Every imported row keeps its source object in `businesses.source_url`
  (`https://www.openstreetmap.org/node/…`) and its fetch date in
  `businesses.last_verified_at`, so attribution travels with the data.
- Anything shown to users from this snapshot must credit OpenStreetMap.

## How it was built

`refresh.php` queries the public Overpass API (`overpass-api.de`, mirror
`overpass.kumi.systems`) with a descriptive `User-Agent`, caches every raw
response in a scratch directory and rebuilds both JSON files from that cache,
so mapping changes can be re-mapped without new requests.

Coverage is defined by OpenStreetMap's own administrative data, not a hand
written list (counts probed 2026-11-17):

1. `townships.json` — every `boundary=administrative` relation at
   `admin_level=7` inside each of the 15 states/regions + Naypyitaw
   (`admin_level=4` relations; the stray `Ranong Province` and two Wa relations
   are excluded). That is ~358 township areas. Township names that repeat
   across states get a `<region>-` slug prefix. Regions with no mapped
   township boundaries (e.g. Naypyitaw) fall back to one area from the region
   relation itself.
2. `places.json` — one query per state/region area (not per township: 350+
   public API requests would be unreasonable) for named objects under
   `amenity`, `shop`, `tourism`, `leisure`, `craft`, `office`, `historic`,
   `natural`, `man_made`, `healthcare`, plus named `railway=station`,
   `aeroway` and `public_transport=station`. Each place is matched to the
   nearest township centre within 25 km; places beyond that keep
   `area_slug = null` and still import. Noisy linear/infra values (rivers,
   runways, surveillance) are dropped.

Objects without a `name`, or tagged `disused:`/`abandoned:`/`proposed:`, are
dropped. OSM tags are mapped onto the app's own taxonomy (category,
subcategory, amenities, payment methods, `opening_hours`) in `refresh.php`;
tags with no app equivalent land in `hours_note` instead of being invented.
Nationwide totals from Overpass (named, nodes+ways, before filters):
47,891 POI-key objects + 7,723 landmark/transport objects, with some overlap
(objects carrying tags from both sets) deduplicated at build time.

## What the snapshot does NOT contain

- Prices, ratings, review counts, photos and menus: OSM has none of these, so
  imported rows start empty (`rating = 0`, no photos) rather than fabricated.
  Reviews and promotions attach to real businesses as users supply them.
- Coverage caveats: OSM is contributor-edited. Coverage outside Yangon and
  Mandalay is thinner; conflict areas are under-mapped. Phone numbers and
  opening hours are as-mapped and may be stale; a place being absent means
  nobody mapped it, not that it closed.
- Fake demo rows: `retired.json` lists the seeded listings that never existed.
  The importer soft-deletes them and pauses their promotions. Real hand-seeded
  markets keep their slug and are matched to their OSM object by name and
  location.

## Regenerating

```bash
php database/data/yangon-osm/refresh.php                # full refresh
php database/data/yangon-osm/refresh.php --only=townships
php database/data/yangon-osm/refresh.php --offline      # rebuild from cache
php database/data/yangon-osm/refresh.php --force        # ignore cache
```

Raw responses and derived polygons live in `$TMPDIR/atutu-osm-cache`
(`OSM_CACHE=/path` to move them); only the two JSON files are committed. Both
files are built in memory and committed together at the end of a successful
run via atomic renames, so an interrupted or rate-limited run writes only
`places.partial.json`, leaves the committed `townships.json` / `places.json`
pair untouched, and exits non-zero. Expect 30–60 minutes for
a cold full run: public Overpass instances are shared, so the script sleeps
between queries and retries with backoff.

## What is committed right now (2026-11-17, measured)

The two files do **not** currently share a scope, which is why the importer
refuses to run without being told which region to keep:

- `places.json` — 8,908 places, scope `Yangon Region relation 5996487`,
  fetched with the six POI keys that were current at that time
  (`amenity`, `shop`, `tourism`, `leisure`, `craft`, `office`). The wider key
  list described above, and therefore `historic` sites, named `railway`
  stations and `aeroway` (Yangon International Airport), are only in the
  database once a refresh has been run with it.
- `townships.json` — 359 `admin_level=7` township areas covering all 15
  states/regions (`meta.country_wikidata = Q836`), of which 45 belong to Yangon
  (`region_slug = yangon`).

Load the guide with:

```bash
php artisan places:import-yangon --region=yangon
```

`--region` keeps only that region's townships and, because a country-wide build
prefixes names that repeat between regions, drops the prefix when the plain
slug is free — so Yangon's Htantabin stays `htantabin-township` instead of
becoming `yangon-htantabin-township`. That keeps the area rows, and the 36
places already attached to them, pointing at the Yangon township rather than
the one in Bago Region. Places whose township was not synced are skipped and
reported, never guessed into a same-named township elsewhere.

`places:import-yangon` also syncs only the townships that fall inside the box
the places occupy (Co Coc Kyun, the Coco Islands 400 km south in the Bay of
Bengal, is in Yangon Region administratively but holds no places, so it is
listed in `retired.json` and stays out of the areas table). Re-running the
command is idempotent, so a snapshot can be refreshed and re-imported at any
time.
