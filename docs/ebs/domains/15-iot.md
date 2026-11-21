# Domain 15 — IoT

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Device telemetry ingestion, hazard/warning surfaces and environmental data.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `devices`, `device_tokens`, `device_events`, `device_locations` | Device registry, lifecycle, location |
| `hazard_bulletins` | Hazard warning surface |
| Weather services | Environmental data feeds |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `iot_device_types` | Type catalogue + expected schema | `name`, `telemetry_schema` JSON |
| `iot_telemetry_readings` | Time-series readings | `device_id`, `type_key`, `value_numeric` DECIMAL, `unit`, `recorded_at` |
| `iot_telemetry_aggregates` | Hourly/day rollups | `device_id`, `type_key`, `bucket_start`, `min`, `max`, `avg` |
| `iot_alert_rules` | Threshold rules per device/type | `workspace_id`, `device_id`, `type_key`, `op`, `threshold`, `is_active` |
| `iot_alerts` | Fired alerts | `rule_id`, `device_id`, `reading_id`, `fired_at`, `acknowledged_at` |

## 4. Rules

- Telemetry ingestion is append-only; aggregates are derived, rebuildable.
- Alert rules reuse the FilterGrammar comparison ops; firing publishes outbox events
  (`device.alert_fired`) so notifications and workflows share one path.
- High-volume tables get retention via `data_retention_policies` (purge after N days).
