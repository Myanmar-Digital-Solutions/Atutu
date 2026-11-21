# YBS stop snapshot

`route-stops.json` backs the stop timelines in the Bus Guide mini app. The
importer (`php artisan ybs:import-stops`) reads it, fills `bus_routes.stops`
with the stop names and `bus_routes.stop_details` with the per-stop detail.

## Sources

- **Route sequences, roads and townships** — [yangonbusroute.com](https://yangonbusroute.com),
  the community-maintained list the route catalogue already credits. Snapshotted
  on 2026-11-06. Each route points at the source page id (`source_url_id`) and the
  direction it came from (`outbound`, `return`, or either one reversed).
- **Coordinates, English names** — [thantthet/YBS-Data](https://github.com/thantthet/YBS-Data)
  (`stops.tsv`), licensed **CC BY-SA 4.0**. Only the coordinate/English metadata
  is joined by stop name; its own route files use an older line numbering and are
  not used.
- [aungphone-mm/yangon-bus](https://github.com/aungphone-mm/yangon-bus) and
  [vincent-paing/Yangon-Bus-Data](https://github.com/vincent-paing/Yangon-Bus-Data)
  carry the same 2017-era stop list. They were checked as a cross-reference but
  not imported, since their line numbering does not match the current catalogue.

## Coverage and caveats

- 116 of the 141 catalogue rows matched a current source direction (both termini
  found in travel order). The remaining 25 rows keep whatever an admin entered,
  or stay empty; the app shows "Ask the conductor" instead of guessing.
- 711 of 1,396 unique stops have coordinates. A coordinate is only joined when
  the name is unique, or when the township/road narrows the candidates to points
  within 500 m. Ambiguous names are left without coordinates on purpose.
- Stop names are the source's current spellings (for example `ဆူးလေ(ပန်းခြံ)`).
  Terminus matching tolerates parenthetical qualifiers, `-`-joined names,
  common suffix differences and Burmese combining-mark order, but does not use
  fuzzy matching for the published data.
- Some source directions were reversed to match the catalogue row's
  origin → destination order (`"reversed": true`).

## Format

```json
{
  "meta": {
    "source": "https://yangonbusroute.com",
    "coordinates_source": "https://github.com/thantthet/YBS-Data",
    "retrieved_at": "2026-11-06",
    "catalog_routes": 141,
    "matched_routes": 116,
    "unique_stops": 1396,
    "stops_with_coordinates": 711
  },
  "stops": [
    {
      "name": "ဆူးလေ(ပန်းခြံ)",
      "road": "မဟာဗန္ဓုလလမ်း",
      "township": "ကျောက်တံတား",
      "name_en": "Sule",
      "road_en": "Maha Bandula Road",
      "township_en": "Kyauktada",
      "lat": 16.7745,
      "lng": 96.1583
    }
  ],
  "routes": [
    {
      "line_number": "1",
      "origin": "လှည်းကူးဈေး",
      "destination": "ဇဝန",
      "source_url_id": 1,
      "direction": "outbound",
      "reversed": false,
      "stops": [0, 1, 2]
    }
  ]
}
```

`routes[].stops` holds indexes into the top-level `stops` array. Optional keys
(`road`, `township`, `name_en`, `road_en`, `township_en`, `lat`, `lng`) are
omitted when the source did not provide them.

## Regenerating

Re-scrape the source pages and rerun the matching/join script, or edit the JSON
directly. Keep `meta.retrieved_at` and the attribution above in sync. Then run:

```bash
php artisan ybs:import-stops
```

The command skips rows that already have stop details unless `--force` is
passed, so admin edits are not overwritten silently.
