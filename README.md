# Life Manager

A private life-management system for the Gallagher household, built on WordPress and made reachable by AI agents through the Abilities API and MCP.

## What it stores

| Type | Post type | Used for |
| --- | --- | --- |
| Item | `life_item` | Anything dated or due: payments, bills, renewals, maintenance, events, tasks, notes. The kind is set with the `life_kind` taxonomy. |
| Asset | `life_asset` | Things items hang off: houses, cars, home systems, appliances, utility services. The body holds the how-to. Assets nest, so the septic tank sits under the Cullane house. |
| Contact | `life_contact` | People and companies to call. |

Every record is stored with the status **private**, whichever way it was saved.

**Recurrence.** A rule is "every N day/week/month/year", optionally pinned to a month ("every year in May"). Marking an item done creates the next occurrence once. Logging a payment or maintenance item with a `parent` completes that parent. So paying a renewal rolls it on to next year and keeps a price history across all the years.

## Data rule

Bank and card details are never stored here. Anything that looks like a card number (Luhn check) or an IBAN (mod-97 check) is rejected. This applies to abilities, the block editor (REST) and ACF fields alike. Service-provider logins, PINs, account numbers and MPRNs are allowed.

## Abilities (category `life-manager`)

| Ability | Read-only | Purpose |
| --- | --- | --- |
| `life-manager/create-item` | no | Create an item, asset or contact. |
| `life-manager/update-item` | no | Change fields; `mark_done` completes and schedules the next occurrence; `append_content` adds to the notes without resending them. |
| `life-manager/delete-item` | no (destructive) | Move a record to the trash (restorable for 30 days). |
| `life-manager/get-item` | yes | Full record, with payment history, sub-assets and open items. |
| `life-manager/list-items` | yes | Filter by kind, status (including `overdue`), due or paid dates, asset, parent and tags. Totals are summed per currency. |
| `life-manager/search-items` | yes | Free text across titles, notes, payee, broker, model, location, installer and company. |
| `life-manager/import-items` | no | Up to 200 records in one call. Records can refer to earlier ones as `"$ref"`. Existing records are skipped, or updated with `on_existing: "update"`, so a batch can be re-run, and `dry_run` previews it. |

All abilities need the `manage_options` capability. You can change this with the `life_manager_capability` filter, for example to let family members in. Each ability is registered with `show_in_rest` and `mcp.public` set.

## Editing screens

If Advanced Custom Fields is active, the plugin registers its field groups in code. The field names are the plugin's own meta keys, so the data doesn't depend on ACF. Don't also create these fields in ACF's admin UI.

## WP-CLI

```
wp life-manager due --days=30          # what's due, as a table
wp life-manager remind [--dry-run]     # email the digest now (once per day)
wp life-manager schedule               # when the automatic digest runs next
wp life-manager export > backup.json   # everything, for portability
wp life-manager export --type=item --format=csv > items.csv
```

**Reminders.** The digest schedules itself with WP-Cron, daily at 08:00 site time, so no server cron job is needed. `wp life-manager schedule` shows the next run. Change the time with the `life_manager_digest_time` filter (e.g. `'07:30'`). To use a server cron job running `wp life-manager remind` instead, return false from `life_manager_wp_cron_digest`.

The digest lists overdue items and anything inside its reminder window. The window defaults to 7 days, 14 for bills and 30 for renewals, and can be overridden per item with `remind_days`. It goes to the site admin email, or the address given with `--to=`.

## Requirements

WordPress 6.9+ (the Abilities API) and PHP 8.1+.

## House Manual page

`[life_manager_manual]` renders a live house manual from the home asset (role `home`) and everything under it: utilities, systems, appliances and garden, with how-tos, photos (featured and attached images), who to call, the maintenance, bills and renewals schedule, and a contacts table. It is generated on every view, so it is never out of date, and it prints cleanly (Print → Save as PDF).

Use `asset="Claremorris house"` (id or exact title) for another property. Viewing needs `read_private_posts` (editors and admins), which can be changed with the `life_manager_view_capability` filter.

## This week dashboard

`[life_manager_this_week]` shows tiles for what's overdue, due this week, coming up in the next 30 days and spent this year. Below them are lists of overdue, this week's and upcoming items, renewals in the next 60 days with the last price paid and the year-on-year change, what was logged in the last two weeks, and this year's spend by property or vehicle and by category. Use `days="7"` and `upcoming="30"` to change the windows.
