# Domain 2 — Marketing

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Campaign management, promotion engines and audience tracking. Ad delivery metrics exist;
audience segmentation rides on existing data.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `ad_campaigns` | Campaign headers with budget/period |
| `ad_daily_metrics` | Daily spend/impression/click rollups per campaign |
| `ad_viewers` | Viewer tracking for campaign reach |
| `promotions` | Promotion definitions |
| `coupons` | Hashed-token coupons (ADR-004 pattern) |
| `discounts` | Discount rules applied at commerce checkout |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `marketing_segments` | Saved audience definitions | `workspace_id`, `name`, `definition` (FilterGrammar JSON), `member_count_cached` |
| `marketing_campaigns` | Org-level campaigns (multi-channel: email/sms/telegram/in-app) | `workspace_id`, `name`, `channel`, `template_id` (message_templates), `segment_id`, `status`, `scheduled_at` |
| `marketing_campaign_jobs` | Per-batch delivery state | `campaign_id`, `total`, `sent`, `failed`, `status` |
| `marketing_leads_scores` | Lead scoring cache | `workspace_id`, `lead_id`, `score`, `computed_at` |

## 4. Events

Consumes `lead.created`/`deal.won` from CRM for scoring; emits `campaign.sent`,
`coupon.redeemed`.

## 5. Rules

- Campaign sends go through `message_templates` + `NotificationService`; volume meters
  post to `usage_records` (e.g. `marketing.sms_monthly_limit`).
- Segment definitions compile through `FilterGrammar` against whitelisted subjects —
  segments can never query arbitrary tables.
