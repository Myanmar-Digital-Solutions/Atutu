# Atutu terminology

Last updated: 2026-11-19

This is the canonical vocabulary for every user-facing surface: the member web app
(`public/web/`), the admin console, the merchant/partner portals and the docs. The
goal is one word per concept, so members, creators, partners and staff all describe
the same thing the same way.

Scope: visible labels, placeholders, toasts, empty states and editorial docs.
Not in scope: API field names, database columns, route paths, class names, CSS
classes, config keys and other identifiers. Those keep their existing names (for
example `user_id`, `contributor_id`, `submission_status`, `/users`, `/books/submissions`).

## Canonical terms

| Use | Not | Meaning |
| --- | --- | --- |
| **Member** | user, account holder | A person with an Atutu account. Use in member-facing copy and in admin people labels. "Customer" is allowed only in commerce and payment contexts (orders, payments, savings, invoices, receipts, reviews) where the person is the buyer. |
| **User base** | users, user count, audience | The aggregate number of members. Analytics/metric only — never one person, never a button or nav label. |
| **Creator** | contributor, author (when the role is content ownership) | A member who publishes content: moments, music, books/eBooks, courses, campaigns. |
| **Contribution** | submission (as a noun) | Content or data a member submits for review: a book/eBook, a dictionary entry, a market-price report. Verbs stay "submit", "submitted for review". |
| **Rewards** | points balance, loyalty (in member copy) | Loyalty points, tiers and redemption. Never money. |
| **Earnings** | rewards, income (as a UI label) | Money a member or creator earns: royalties, ride/delivery income, job pay, sales payout. "Earn" is the verb and the home intent group. |
| **Business** | doing business (as a label), merchant (for the account type) | The business intent group and business accounts. "Doing business" is editorial prose only, never a nav label. "Merchant" stays for merchant-portal operators. |
| **Voice input** | voice search | The microphone control and every message about dictation. "Voice search" survives only in code identifiers and legacy comments. |
| **Search** | find (as a label), lookup | The action and label for search inputs, placeholders and buttons. "Find" stays the home intent group; editorial prose ("Find what you need") is fine. |
| **Live** | realtime (in UI copy) | Something active or available now: live calls, live rides, a product that is live in the catalog. |
| **Realtime** | live (technical status) | The WebSocket/connection layer and technical docs. Allowed in the connection-status title; do not use as a general synonym for Live. |
| **Short** | reel, clip, video, story (in UI copy) | One vertical video in the Shorts module. The module is "Shorts"; a single item is "a short". "Clip" survives only in code identifiers (`short_id`, `.short-card`) and in editorial prose. Never "story" — that word means a disappearing post. |
| **Shorts** | short videos, the shorts feed | The module and its launcher tile. Use the capitalised name in nav, titles and empty states ("Back to Shorts"), not a description of the format. |
| **Fixture** | match card, game, listing | One scheduled broadcast in the Live hub: the row, its kickoff and its contestants. The schedule page label is "Live schedule"; "The fixture" labels the detail block. "Match" stays acceptable in prose and in code (`live_matches`). |
| **Broadcaster** | channel, streamer, provider (for sports) | The partner whose camera the match belongs to. Atutu points at a feed, it never films one — so say "on the broadcaster that holds it"/"who broadcasts it", never "our channel" or "the streamer". The match eyebrow reads `on {broadcaster}` for this reason. |

## Rules

1. **One concept, one word.** Do not alternate synonyms in the same flow. Pick the
   canonical term from the table.
2. **Members, not users, in visible copy.** "Users" is acceptable only in code,
   API/route names, SQL and technical docs. Admin tables, filters and page titles
   say Member/Members.
3. **User base is a metric.** Label aggregate counts "User base" or "Active members";
   never label a list row or a person "user base".
4. **Creators contribute.** A person is a Creator; the thing they submit is a
   Contribution. The royalty-split role formerly called "Contributor" is now "Creator"
   in the UI; the `contributor_id` field and `contributors` route stay as they are.
5. **Rewards are points; Earnings are money.** A member earns Rewards points and
   money Earnings. Do not use "earnings" for points or "rewards" for a payout.
6. **Voice input, not voice search.** Mic-driven text entry is Voice input, whether
   it fills a search field, a form or a chat box. A control that literally performs a
   search can describe the result ("Search by voice") in prose, but the feature label
   is Voice input.
7. **Live is UI, Realtime is plumbing.** If a member sees it, write Live. If an
   engineer or a connection badge sees it, Realtime is allowed.
8. **Search is the action; Find is a place.** Inputs, placeholders and buttons say
   Search. The home intent group stays Find.
9. **Verbs keep their natural form.** "Submitting for review", "earning royalties"
   and "doing business" are sentences, not labels. Use the canonical noun for labels.

## Surfaces

- Member app: `public/web/index.html`, `public/web/app.js`
- Admin: `resources/views/admin/**`, `public/admin-voice-search.js`
- Merchant, partner and portal: `resources/views/merchant/**`, `resources/views/partner/**`, `resources/views/portal/**`
- Docs: `README.md` and `docs/**`

Run a quick audit before shipping copy changes:

```bash
grep -rIn -i -E "voice search|\\bcontributors?\\b|\\bsubmissions?\\b|>[^<]*\\bUsers?\\b" \
  public/web resources/views --include='*.html' --include='*.js' --include='*.blade.php'
```

Known exceptions: code identifiers, CSS classes, API paths, `Deleted user` fallbacks
in exported CSV headers that must match the API, and historical audit documents.
