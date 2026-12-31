# Event Planner (EMS) API v1 — contract

This is the contract for **laksamana-office-vue**, the old laksamana-office if it migrates, and any other app.

- **Base URL:** `/api/v1/event`
- **Auth:** `Authorization: Bearer <token>`, obtained from `POST /api/v1/auth/login {login, pin}`. The account needs module `event` in its effective grants (the old page's SSO gate applies the same rule). One exception: `GET /events` (the list, with its filters) is also open to module `marketing`, whose calendar draws the EMS events read-only; every other path, and every write, stays `event` only.
- **Envelope:**
  - success: `{data, meta?}`
  - failure: `{error: {code, message, details?}}`
- **Fields:** records are the app's own objects (`title`, `start_datetime`, `talent_id`, `qr_token`, …), exactly as stored in each row's `data` JSON. Nothing is renamed. Bodies are stored as sent: an empty string stays `""`, it is never turned into `null`.
- **Akses Halaman:** the Panel's per-page rights (`emsPerm()` × the user's peran, and approval by *manajemen*) are enforced by the app, as they were with the old open backend. v1 gates on the module only.

Unlike the legacy `saveAll`, which sends the whole state on every save, every v1 write touches only the record, document or setting it names, and it is version-checked. All v1 writes take the same MySQL lock as legacy saves (`GET_LOCK('<db>:ems_save')`), so v1 and an old Event Planner tab serialise against each other.

## Screen → endpoint map

The Panel's menu (`TITLES` in `deploy/event/index.html`):

| Screen | Endpoints |
|---|---|
| Dashboard, Report & Analytics, Event History, Event Performance | `GET /state` (the app aggregates client-side), or the collections below |
| Event Pipeline, Approval Flow | `/events` (`status`, and the `pengajuan` object inside the record) |
| Event Calendar | `/events?from=&to=`, `/schedules?from=&to=`, `/calendar-extra?from=&to=` |
| Talent Management | `/talents`, `POST /files` for documents (KTP, NPWP, contract, portfolio) |
| Talent Schedule | `/schedules` (`talent_id`, `event_id`, `date`, `start_time`, `end_time`, `status`), `/recurring-rules`, `settings/entertainmentRules` |
| Fee & Pembayaran Talent | `/talent-payments`, `POST /files` for transfer receipts |
| Perencanaan Event | `/events`, `/event-details/{eventId}` (rundown, budget, sponsors…), `/ideas` |
| Event Management | `/events`, `/event-details/{eventId}`, `POST /files` for posters |
| Ticketing | `/ticket-classes`, `/seats`, `/orders`, `/tickets`, `/refunds`, `settings/layoutTemplates` (seat-map templates) |
| Check-In (Hari H) | `/ticket-classes?event_id=` → `/tickets?ticket_class_id=`, `/seats?event_id=` (live seat map), `GET/POST /checkins` |
| Event Idea Bank | `/ideas` |
| Performa Omset & Bonus | served by the kompas module (`GET /api/v1/kompas/performa/event`), not here |
| Hak Akses | client-side; the Panel's display role is `settings/role` |
| Finance > Omset > Breakdown Sumber (another module) | `GET /events-on/{date}` |

## Bootstrap & diagnostics

| Method | Path | Returns |
|---|---|---|
| GET | `/state` | The full state, the same as legacy `getAll`: the twelve collections, `checkins` (newest 2000), `eventDetails` (map `eventId → detail`), `entertainmentRules`, `role`, `layoutTemplates` |
| GET | `/stats` | Row count per table, `blobChars`/`blobMB` (size of the state), `env`, `db`, `versi` |
| GET | `/events-on/{date}` | `date` = `YYYY-MM-DD`. The events of that day that actually happen: status NOT Planning/Draft/Cancelled (a drop list on purpose; old rows still say `Today`/`Finished`). Items: `{id, nama, status, venue, picName, inputOleh, inputOlehId, mulai}`, `mulai` in WIB (`Y-m-d H:i:s`). `422` on a bad date. **Open to `event` and `kompas`** (Breakdown Sumber Omset). |
| GET | `/events-range?dari=&sampai=` | The events of a date range that actually happen (same drop list), for the BD calendar. **Open to `event`, `marketing` and `bd`**. Calendar fields only, no money: `{items: [{id, judul, tanggal, jenis: 'event', status}], dari, sampai}`. |

## Records

Resources: `talents`, `events`, `schedules`, `recurring-rules`, `talent-payments`, `ticket-classes`, `seats`, `orders`, `tickets`, `ideas`, `refunds`, `calendar-extra`.

| Method | Path | Notes |
|---|---|---|
| GET | `/{resource}` | All records, in legacy `getAll` order. `meta.total`, `meta.versions` = `{id: version}`. Filters below. |
| GET | `/{resource}/{id}` | One record. `meta.version` + `ETag`. |
| POST | `/{resource}` | Body = the record. `id` is optional: when absent, the app's `uid()` shape is generated (`id` + 7 chars of `[0-9a-z]`). `createdAt`/`updatedAt` are stamped. On `events`, `createdBy`/`createdById` are **always** the acting user (the body cannot set them); Finance reads them back through `events-on`. On `orders`, `created` (ISO) is set when absent. `201`. `409 already_exists` if the id is taken. |
| PUT | `/{resource}/{id}` | Replace the whole record (fields not sent are dropped; `createdAt`, `created`, `createdBy`, `createdById` are kept). A body `id` must match the URL. Needs a version. |
| PATCH | `/{resource}/{id}` | Shallow merge of the top-level fields. Needs a version. |
| DELETE | `/{resource}/{id}` | Needs a version. → `{deleted: true}`. Deletes only that row: removing an event does not remove its schedules or tickets (the old app cleans those up itself, one save at a time). |

**Filters** on `GET /{resource}`:

- any indexed column, exact match: `event_id`, `talent_id`, `status`, `ticket_class_id`, `order_id`, `order_item_id`, `seat_id`, `qr_token`, `payment_status`, `category`, `period_month`, `type`, …
- `from` / `to` (`YYYY-MM-DD`, inclusive) on the collection's date: `schedules` and `calendar-extra` by `date`, `events` by the WIB date of `start_datetime`, `recurring-rules` by `valid_from`
- `updatedSince` (ms): records whose version is newer

`tickets` carry no `event_id` column (legacy stores only `order_item_id`, `ticket_class_id`, …). `GET /tickets?event_id=` is still supported: a ticket matches when its own `event_id` (when present) equals the filter, otherwise when its order (`order_item_id`/`order_id` → `orders.event_id`) does. A ticket without a matching order is excluded.

The indexed columns are derived from the record exactly as legacy does: `start_datetime`/`end_datetime`/`checked_in_at` are stored in **WIB** (the record keeps the app's ISO/UTC value), `date` feeds the `tanggal` column, `start_time`/`end_time` keep their first 8 characters, numbers are `intval`, flags are `0/1`.

**`tickets.qr_token` is unique.** A create or update that reuses another ticket's token is refused with `409 duplicate` (the legacy `saveAll` would silently overwrite the other ticket instead, see #100).

### Schedule batch (roster save)

`POST /schedules/batch` writes many schedules at once: one `ems_save` lock and ONE transaction, so it is all or nothing. Registered before the `{resource}` routes (it does not clash with `POST /{resource}`).

Body (all three lists optional, 1 to 300 operations in total):

```json
{ "create": [ {"talent_id": "t1", "date": "2026-12-01", "start_time": "19:45", "end_time": "22:30", "status": "Scheduled"} ],
  "update": [ {"id": "id…", "version": 1764000000000, "fields": {"start_time": "20:00"}} ],
  "delete": [ {"id": "id…", "version": 1764000000000} ] }
```

- **create**: stamped like `POST /schedules` (`id` optional, `createdAt`/`updatedAt`). Required: `talent_id` (non-empty string), `date` (`YYYY-MM-DD`, a real date), `start_time`/`end_time` (`HH:MM`, 24h, start < end). Other fields are stored as sent (an empty string stays `""`).
- **update**: merged like `PATCH` (`createdAt` and friends cannot change; `fields.id`, if sent, must equal `id`). Only the keys present in `fields` are validated, so an old odd row can still be edited in other fields. When a time key is sent, start < end must hold on the merged row (first 5 characters; the column may hold `HH:MM:SS`).
- **delete**: needs the version.
- Ids must be unique across the three lists. Applied in the order update, delete, create.

Success `200`: `{data: {created: [record…], updated: [record…], deleted: [id…]}, meta: {versions: {id: version}}}`. `versions` covers created and updated rows and is always a JSON object.

| Status | `error.code` | When |
|---|---|---|
| 422 | `validation_failed` | Bad shape, 0 or more than 300 operations, a duplicate id, a bad date/time/talent. `details.baris` = `[{index, operation, reason}]` (`index` is the position inside its own list; every bad row is listed). Nothing is saved. |
| 404 | `not_found` | Unknown id in `update`/`delete`. `details` = `{id, index, operation}`. |
| 409 | `version_conflict` | Stale version. `details` = `{id, current}` (the live record). |
| 409 | `already_exists` | A created `id` is taken. `details.id`. |
| 409 | `jadwal_bentrok` | Double booking, checked **on the server** after all operations are applied. A created row, or an updated row whose talent, date, time or status changed, may not overlap another row of the same talent on the same date unless one of them is `Cancelled` (overlap = `a.start < b.end && b.start < a.end`; back-to-back is fine; times compare on their first 5 characters). Covers stored rows and the other rows of the same request. `details.bentrok` = `[{id, talent_id, date, start_time, end_time, dengan: {id, start_time, end_time}}]`; a pair inside the request is listed once. Everything is rolled back. |

Without the `event` module: `403 module_not_granted`.

## Event details

One document per event (rundown, budget, sponsors, …), the app's `eventDetails[eventId]`.

| Method | Path | Notes |
|---|---|---|
| GET | `/event-details` | Map `eventId → detail`; `meta.versions` = `{eventId: version}` |
| GET | `/event-details/{eventId}` | One detail + version |
| PUT | `/event-details/{eventId}` | Creates it when there is none (no version needed, `201`), otherwise replaces it (version required: `428` without, `409` when stale) |
| DELETE | `/event-details/{eventId}` | Needs a version |

## Check-ins (append-only)

| Method | Path | Notes |
|---|---|---|
| GET | `/checkins` | Newest first, at most 2000 (`?limit=` lowers it). Filter `?ticket_id=`. `meta.total`. Cancellation rows are listed like any other row: the trail stays intact. |
| POST | `/checkins` | Body `{ticket_id, gate?, result?, id?, checked_in_at?}`. `ticket_id` is required. `staff` is **the acting user's name** (the body cannot set it). `checked_in_at` defaults to now (ISO UTC). `201`. An existing id is never overwritten: `409 already_exists`. |
| POST | `/checkins` (cancel) | Body `{batalDari: <id>, ticket_id?, id?, checked_in_at?}`. Appends a **cancellation row** that corrects the named check-in; nothing is deleted (owner decision 2026-09-29 — the old "Batalkan" deleted the row, v1 keeps it). `ticket_id` may be omitted (taken from the cancelled row); when sent it must match that row. `404 not_found` when the named check-in does not exist, `422` when it is itself a cancellation or the ticket does not match. `201`. |

There is no update or delete: attendance is never rewritten, as in legacy.

**Presence rule** (clients apply it to `GET /checkins` and the `checkins` list in `/state`): group the rows by `ticket_id`; the newest row wins (`checked_in_at`, then `id`). The ticket counts as checked in only when that row has **no** `batalDari` — a ticket whose latest row is a cancellation counts as not checked in, even though the cancelled rows are still listed. (The ticket's own `status` is a separate record: set it back to `Valid` with `PATCH /tickets/{id}` when the app needs the old "kembali berlaku" behaviour.)

## Settings

Keys: `entertainmentRules` (list, default `[]`), `role` (string, default `"Director"`), `layoutTemplates` (list of seat-map templates, default `[]`).

| Method | Path | Notes |
|---|---|---|
| GET | `/settings` | All three; `meta.versions` = `{key: version}` |
| GET | `/settings/{key}` | Value + version |
| PUT | `/settings/{key}` | Body `{"value": …}` (not `null`, which legacy treats as "not sent"). Version required. |

### `jamTalent` (v1 only)

Default talent hours for the roster screen. It lives in the same `settings` table but is **not** one of the three keys above: `GET /settings`, `GET /state`, legacy `getAll`/`saveAll` and `admin/reset` do not know it and never touch it.

| Method | Path | Notes |
|---|---|---|
| GET | `/settings/jamTalent` | Value + `meta.version` (content hash). Default `{"kategori": {}, "talent": {}}`. |
| PUT | `/settings/jamTalent` | Body `{"value": {kategori, talent}}`. Version required (`If-Match` or `?version=`): `428 version_required`, `409 version_conflict` (`details.current`), like the other settings. |

```json
{ "kategori": { "Band": [ { "id": "b1", "nama": "Utama", "mulai": "19:45", "selesai": "22:30", "hari": [], "bawaan": true } ] },
  "talent":   { "<talent_id>": { "mulai": "20:00", "selesai": "22:00" } } }
```

- `kategori`: map category → list of slots `{id, nama, mulai, selesai, hari, bawaan}`. `id` is unique inside its category. `hari` is a list of integers 0..6 (0 = Monday … 6 = Sunday); `[]` = every day. `bawaan` is a boolean.
- `talent`: map talent id → `{mulai, selesai}`.
- Times are `HH:MM` (24h) with `mulai` < `selesai`. Anything else is `422 validation_failed` (`details.errors` lists the problems).
- `kategori` and `talent` are **always JSON objects**, also when empty or when a key looks numeric, in responses and in the stored value; the version hash is computed on that same form, so the version a GET returns is the one the next PUT checks. `hari` is stored sorted and de-duplicated; unknown keys are dropped.
- Changing it never changes saved schedules.

### `jadwalOff` (v1 only)

Talent days off (owner request, Dec 2026): a category, or one of its `jamTalent` slots, needs no talent on a date. The Event dashboard's "jadwal talent belum diisi" warning (today … H+3) skips what is off; Talent Schedule shows it. Like `jamTalent` it is not one of the three legacy keys.

| Method | Path | Notes |
|---|---|---|
| GET | `/settings/jadwalOff` | Value + `meta.version`. Default `{}`. |
| PUT | `/settings/jadwalOff` | Body `{"value": {date: [entry…]}}`. Version required, `409`/`428` like `jamTalent`. |

```json
{ "2026-12-03": [ { "kategori": "DJ", "slot": "", "alasan": "Renovasi stage" },
                  { "kategori": "Band", "slot": "b1", "alasan": "" } ] }
```

### `mitra` (v1 only)

Partner database (owner request, Dec 2026): Event › Database Mitra, and the partner picker of a partnership event's briefing (E.2). A list of at most 1000 rows; every field is a string (max 2000), `id` and `nama` are required and ids are unique. Unknown keys are dropped.

| Method | Path | Notes |
|---|---|---|
| GET | `/settings/mitra` | Value + `meta.version`. Default `[]`. |
| PUT | `/settings/mitra` | Body `{"value": [row…]}`. Version required, `409`/`428` like `jamTalent`, `422` with `details.errors`. |

```json
[ { "id": "mtr1", "nama": "Riau Barber", "pic": "Andi", "wa": "0812…", "email": "", "bidang": "Komunitas", "alamat": "", "catatan": "" } ]
```

- Keys are real dates `YYYY-MM-DD`; each is a list of at most 100 entries `{kategori, slot, alasan}`.
- `kategori`: 1–100 characters. `slot`: a `jamTalent` slot id of that category, or `''` = the whole day. `alasan`: at most 200 characters.
- Dates with an empty list are dropped; the same `kategori` + `slot` twice keeps the last one. Stored sorted by date, always a JSON object.
- Never changes saved schedules.

## Files

Talent documents (KTP, NPWP, contracts, portfolio), transfer receipts and event posters. Stored on disk as `ev_<16 hex>.<ext>` in `EVENT_DATA_DIR/files`, the same folder and names as the old backend. Records keep only the pointer `{key, name, size, at}`.

| Method | Path | Notes |
|---|---|---|
| POST | `/files` | Body `{dataBase64, fileName, mimeType}` (a `data:` prefix is allowed). Images (jpg/png/webp/gif) or PDF, at most 8 MB. `201` → `{key, name, size, at}`. `422 invalid_file` with the legacy reason (`file kosong`, `hanya gambar (jpg/png/webp/gif) atau PDF`, `base64 tidak valid`, `file melebihi 8MB`). |
| GET | `/files/{key}` | The file, with its content type. `404` when missing. |

There is **no orphan cleanup**, on purpose: a KTP scan that is still referenced must never be swept away. Unused files only cost disk space.

## Versions and conflicts

- A record's `version` is its `updated_at` column (epoch ms). A successful write stamps `max(now, stored + 1)` into the column and into `data.updatedAt`, so an older copy saved later by an old tab (legacy `saveAll`) cannot overwrite it: the legacy `updated_at` guard refuses older stamps.
- Settings versions are a hash of the stored value.
- Send the version as `If-Match` (quotes optional) or `?version=`.

| Status | `error.code` | When |
|---|---|---|
| 401 | `unauthenticated` | No or bad token |
| 403 | `module_not_granted` | No `event` module |
| 404 | `not_found` | Unknown id / key, or a `batalDari` that names no check-in |
| 409 | `already_exists` | Create with a taken id (record or check-in) |
| 409 | `duplicate` | A reused ticket `qr_token` |
| 409 | `version_conflict` | Stale version; `details.current` is the live record / value (batch: also `details.id`) |
| 409 | `jadwal_bentrok` | Schedule batch: double booking, `details.bentrok` |
| 422 | `validation_failed` / `invalid_file` | Bad body, bad `jamTalent`, bad schedule batch (`details.baris`), bad date, bad file, a `batalDari` that is not a check-in id, cancelling a cancellation, or a `ticket_id` that does not match the cancelled check-in |
| 428 | `version_required` | Update/delete (or replacing an existing detail) without a version |

## Admin — reset (G-13, #187)

| Method | Path | Notes |
|---|---|---|
| POST | `/event/admin/reset` | **Module admin.** `{konfirmasi: "KOSONGKAN"}` (case-insensitive) — "KOSONGKAN SEMUA DATA" of the old Pengaturan. Empties every record collection (talents, events, schedules, recurring rules, talent payments, ticket classes, seats, orders, tickets, refunds, ideas, calendar extra) and the event details, under `ems_save` in one transaction; `entertainmentRules` back to seven blank days, `role` "Director". **Check-ins stay** (append-only); seat holds and `layoutTemplates` are not touched. (The old page sent an empty state through saveAll, which never empties a table — this endpoint does what the button says.) → `{reset: true, jumlah: {collection: rowsDeleted}}` |

## Box office (tickets sold by the crew)

Module `event` or `reservasi` (neither needs the other). With `reservasi` only, a person acts as `kasir` but may also lock and unlock seats, mark arrivals, correct money and remove a proof; no promos, plan, template or recap. Every write from `reservasi` alone needs that panel's "Input Reservasi" right at level Ubah (`master.perms.input`), else 403 `role_not_allowed`; reading does not; `GET /event/ticketed-events` lists the events on sale. A booking is an ordinary EMS order (`recorded_via: "office"`); nothing new is stored in separate tables. One seat has one owner: the same `tix` lock and `UNIQUE(seat_holds.seat_id)` as the public shop.

| Method | Path | Body |
|---|---|---|
| GET | `/event/events/{id}/seat-map` | — → `{objects, bookings (each with `tickets` and `arrived`), classes: [{id,name,price,seated,total,free}], categories: [{key,name,total,free,price_min,price_max}], unpaid: {count,amount}, reservations: [{name,time,table,pax}]}`; `reservations` = table bookings that sit on a floor this event sells; seat `checked_in` follows the check-in log; seat `status`: `free`, `unpaid`, `paid`, `checked_in`, `locked`, `online` |
| POST | `/event/events/{id}/bookings` | `{key, channel: pesan_dulu\|on_the_spot, name, phone?, notes?, ticket_only?, seats?: [{id, price?, reason?}], general?: [{class_id, qty, price?, reason?}], payment?: {method, approver?, reason?}}` → the order, 201 |
| POST | `/event/bookings/{orderId}/payments` | `{key, method, approver?, reason?}` → the order. `amount` for a part (DP), empty = the rest; see Part payments |
| POST | `/event/bookings/{orderId}/cancel` | `{reason, forfeit?}` — not fully paid bookings only; the seats are free again |
| GET | `/event/events/{id}/bookings` | `q`, `kolom` (semua/meja/kursi/nama/hp), `status` (belum/dp/lunas/batal/refund; without it only Pending and Paid orders), `area`, `category` (vip/regular+/regular: orders with a ticket of that class), `method`, `sort` (name/seats/tickets/total/paid/remaining/status/channel) + `dir` (asc/desc), `page`, `perPage` (≤100) → orders, newest first unless sorted; `meta: {total,page,perPage,areas,categories:[{key,name,tickets,arrived}]}` (tickets and arrivals of the whole event, unfiltered); each order carries `tickets` and `arrived` |
| GET | `/event/ticket-recap` (and `.csv`) | module `event` or `finance`; `event_id`, `dari`, `sampai` (payment date, WIB), `method`, paging → `{summary, events, rows}`. `summary.voucher_snack {count, orders, rows:[{order_id, event, name, voucher, count, tickets}]}` counts the snack voucher numbers typed on live orders (`001-010` = 10); `summary.voucher_makan {tickets, orders, amount}`. **Already part of the cashier omset — never add it again** |
| POST | `/event/bookings/{orderId}/contact` | `{name, phone?, jenis?}` — module `event` or `reservasi`; box-office orders. `jenis` = `paket` / `tiket_saja` / `open_bill`, stored as `ticket_only` and `open_bill` (booking takes the same two flags). Also renames the tickets. Order rows and seat-map bookings carry `log: [{at, by, action, note}]`, the activity trail of the order |
| POST | `/event/bookings/{orderId}/void` | `{reason, key?}` — Manajemen, module `finance` or `reservasi`. Voids one payment (`key`, default the latest); a booking that was fully paid goes back to not fully paid, tickets Cancelled, seats held again; refused after check-in |
| POST | `/event/bookings/{orderId}/corrections` | `{reason, payment?: {key, method, amount}, total?, remove?}` — Manajemen, module `finance` or `reservasi`; box-office orders. `payment` replaces that line (the old one stays, voided); `total` changes the price (not below what was received); `remove` voids every payment and cancels the order. No longer fully paid: tickets Cancelled, seats held again (`409 checked_in` after check-in); becoming fully paid issues tickets. Compliment lines cannot be edited. `409 refund_pending`, `not_pending`, `payment_voided`; 422 `bad_amount`, `compliment` |
| PUT | `/event/events/{id}/promos` | module `event`, not the Kasir role. `{promos: [{id?, name, type: "bertingkat"\|"gratis", class_ids, active?, tiers?: [{min, price}], buy?, free?}]}` replaces the event's promos (kept in event settings); `seat-map` returns them as `promos`. `bertingkat`: price per ticket of the highest `min` reached, else the list price. `gratis`: every `buy`+`free` tickets, `free` of them cost 0 (`422 promo_not_met` below that). A booking takes `promo_id`; the server prices the tickets of `class_ids` and stores `promo: {id, name}` on the order (ignored for compliment; `409 promo_gone` if removed or switched off) |
| POST | `/event/bookings/{orderId}/proofs` | module `event` or `reservasi`. `{dataBase64, fileName?, mimeType?}` — proof of payment (jpg/png/webp/gif/pdf, 8 MB, max 10 per order) → the order, 201. Orders carry `proofs: [{key,name,at,by}]`. `422 invalid_file`, `409 too_many` |
| GET | `/event/bookings/{orderId}/proofs/{key}` | module `event`, `reservasi` or `finance`; the file, only when it is a proof of that order |
| DELETE | `/event/bookings/{orderId}/proofs/{key}` | Manajemen, module `finance` or `reservasi`; takes it off the order (the file stays) |
| PUT | `/event/events/{id}/seat-map` | `{version, objects:[{id?, kind, shape, label, meja, area, floor, class_id, capacity, x, y, w, h}]}` — the whole plan; `version` comes from the GET. 409 `stale_layout`, `seat_in_use` (a booked, sold or locked seat cannot be deleted or renumbered; it may move. A table with extra chairs cannot be deleted or renamed), 422 `duplicate_number`, `no_class`. Seated class quota follows the seat count |
| POST | `/event/bookings/{orderId}/move` | `{moves:[{from, to}]}` seat ids (1–100) — same class, every `to` free; all move or none; the QR stays. Paid orders (online too) and unpaid crew bookings. 422 `class_differs`, `unknown_seat`, 409 `seat_taken` |
| POST | `/event/bookings/{orderId}/seats` | add to a booking `{key, seats:[{id, price?, reason?}], general:[{class_id, qty, price?, reason?}], payment?:{method}}` — crew bookings, unpaid or paid. Unpaid: the total grows, no `payment`. Paid: `payment.method` required (the difference is received at once), stays `Paid`, new tickets only, old QR keeps working; a compliment order adds at Rp0. 422 `payment_required`, `reason_required`, `no_price`; 409 `seat_taken`, `quota` |
| POST | `/event/bookings/{orderId}/exchange` | upgrade / downgrade `{key, give:{seat_ids?, standing?}, seats?, general?, change, method?, reason?}` — as many places taken as given up (422 `count_differs`). `change` = how the total moves: `>0` pays the difference (`method` required on a paid order), `0` price stays, `<0` cheaper (Reservasi, Manajemen, Finance); money going back is Manajemen only, needs `method`, kept as a negative payment line that cannot be edited or voided (409 `refund_line`). Old tickets of the places given up are cancelled, new ones issued; 409 `checked_in`. Order rows carry `lines:[{seat_id, price, capacity}]` |

Snack vouchers are a bonus, recorded only as text (the voucher numbers), never money: `voucher` (string, max 200) is optional on `POST .../bookings` and on `POST /event/bookings/{orderId}/contact`, where a sent value replaces the old one (empty clears it) and is logged. Order rows carry `voucher`.
| POST | `/event/bookings/{orderId}/refunds` | `{amount, method, reason}` — a paid order or a booking with a DP; `amount` 1..money received; `method` = how it goes back (not `compliment`). Creates a `Pending` refund; while it lives, paying and cancelling answer 409 `refund_pending`. 409 `refund_exists`, `nothing_paid`, `already_refunded`; 422 `bad_amount` |
| POST | `/event/refunds/{refundId}/approve` | Manajemen. In one transaction: order `Refunded`, tickets cancelled, seats free, class `sold` back, `order.refund` set. Also finishes an old approval that only changed the request. 409 `already_refunded`, `checked_in`. Rejecting stays `PATCH /event/refunds/{id}` |
| GET | `/event/bookings/{orderId}/tickets` | `[{id, number, qr, status, class, seat, table, floor}]` — the order's live tickets |
| POST | `/event/bookings/{orderId}/arrivals` | Body `{arrived}`: the number of this order's tickets that should be inside (1 to the ticket count). Appends check-ins for the missing ones; sending the same number again adds nothing, and it never takes anyone out (see `arrivals/undo`). Paid orders only (`409 not_paid`). Module `event` or `reservasi`. Returns `{arrived, tickets}`. |
| POST | `/event/bookings/{orderId}/seats/remove` | `{key, reason, seat_ids?, standing?, extras?: [{line, note, qty}], method?}` — takes places entered by mistake off a booking that stays; their tickets stop working. Money above the new total: without `method` the latest payments are lowered (never received, old lines struck out), with `method` it goes back to the guest (**Manajemen**, a negative payment line). 422 `all_removed` (use `corrections` `remove`), `no_price`; 409 `checked_in`, `unknown_seat` |
| POST | `/event/bookings/{orderId}/extras/table` | `{line, meja, floor}` — puts an extra chair at a table of the plan; `line` from the row's `extras: [{line, note, qty, price, tier, meja, floor}]`. An extra row in a booking takes `meja` + `floor` too, then `note` is optional. Seat-map `bookings` include paid orders that only have extra chairs. 422 `unknown_table`, 404 `not_found` |
| POST | `/event/bookings/{orderId}/arrivals/undo` | `{arrived}` — the number that should stay inside (0 up): the last ones in are taken out with cancellation rows on `/checkins`. Returns `{arrived, tickets}`. Module `event` or `reservasi` |
| GET | `/event/bookings/{orderId}/departures` | Who can go home and who can come back: `{leave, back}`, each `{seats: [{id, label, meja, floor}], standing, extras: [{line, note, qty, …}]}`. `leave` lists only guests marked as arrived |
| POST | `/event/bookings/{orderId}/departures` | Guests go home: `{key, seat_ids?, standing?, extras?: [line]}`. Their chairs and standing places are on sale again, at the counter and online. Tickets, money, sold counts and `arrived` stay; order rows and seat-map bookings carry `left` (how many went home), a given-up chair has `id: ""` and `left: true` on order rows. The class keeps `left` too: places free = `quota - sold + left`. Returns `{left, tickets}`. 409 `not_paid`, `guests_changed`. Module `event` or `reservasi` |
| POST | `/event/bookings/{orderId}/departures/undo` | The same guests are back, same body: the same chairs, while they are free. 409 `seat_taken`, `quota`, `table_off`, `guests_changed`. While guests are away, moving, exchanging or removing their chairs, a refund and voiding the payment answer 409 `guests_left` |
| POST | `/event/bookings/{orderId}/seats/undo` | `{key}` — takes one addition back (`additions: [{key, note, amount, at, by}]` on order rows): places free, tickets Cancelled, its payment voided. 409 `addition_changed` (moved to another class, exchanged or repriced since), `has_payment` (paid together with the order), `checked_in`; 404 `not_found` |
| POST | `/event/bookings/{orderId}/restore` | — a cancelled or removed booking comes back as it was; payments struck out by the removal count again, a paid one gets new tickets. 409 `not_cancelled`, `seat_taken`, `quota`. With money on it: Manajemen, module `finance` or `reservasi` |
| GET | `/event/seat-templates` | `[{id, name, seats, tables, floors, created, by, builtin}]` |
| POST | `/event/seat-templates` | `{name, event_id}` — keeps that event's plan (no prices, bookings or locks); max 20 |
| DELETE | `/event/seat-templates/{id}` | saved templates only |
| POST | `/event/events/{id}/seat-map/template` | `{template_id?, replace?}` — default the house plan. `replace` only while no seat is booked, sold or locked; it reuses a class of the same category ("Reguler+" = "Regular+") and removes the old plan's classes that were never sold or ordered |
| POST | `/event/events/{id}/seat-map/refresh` | `{version?}` — bring a plan laid from the house plan up to date: seats and tables by floor and number take its position, missing ones are added; signs and loose chairs become the house plan's, seatless tables that left it are removed, except the Regular tables of Lantai 2 (51–55, 61–69, 71–75, 81–87), which never need seats: Regular is sold by quota; numbered seats stay, orders untouched. A seat the house plan does not have goes along with its table; only 209, 210 (KC 1) and 257, 258 (KC 2) of older plans are removed, and only while free. Tables the house plan switches off (VIP 1–3) arrive switched off; one already on the plan keeps its switch. With real Regular tables on Lantai 2, the chairs only drawn there stay out. Without `version`: summary only. 409 `not_house`, `stale_layout` |
| PUT, PATCH | `/event/ticket-classes/{id}` | a seated class with seats on the plan keeps the plan's quota and stays seated: 422 `quota_from_plan` |
| POST | `/event/events/{id}/seat-locks` | `{seat_ids, locked, reason}` (reason required to lock). Module `event` (not the Kasir role) or `reservasi` |

- `key`: made by the client once per button press; sending it again returns the same order and takes no second payment.
- `method`: `qris_bri`, `qris_bca`, `qris_mandiri`, `cash`, `transfer_uob`, `edc_bri`, `edc_bca`, `compliment` (needs `approver` and `reason`; amount 0).
- `price` differs from the class price → `reason` required. `general.price` is per ticket.
- Unpaid: `payment_status: "Pending"`, `due_at` (24 h, at most 18:00 WIB the day before the event). Nothing releases it by itself; there is no `expires_at`.
- Order extras: `channel`, `ticket_only`, `due_at`, `payments[]`, `log[]`, per item `list_price`, `price`, `price_reason`, `meja`, `floor`.
- Roles (from the user's `keterangan`, module admin = manajemen): `kasir` may book, take payment and cancel; locks and the template are refused (403 `role_not_allowed`). The generic `/event/seats` and `/event/orders` writes are **not** role-gated.
- Errors: `seat_taken` (409), `quota` (409), `already_paid` (409), `not_pending` (409), `not_on_sale` (409), `layout_exists` (409), `no_price`, `reason_required`, `unknown_seat`, `unknown_class` (422), `busy` (503).
- A seat with status `Locked` is now `held` in the public seat map and refused at checkout (the legacy shop sold it).

**Part payments (DP).** `payments[].amount` / `payment.amount`: empty = all that is left; 1..remaining, else 422 `bad_amount`. The booking stays `Pending` (seats held, no tickets; seat status `partial`) until nothing is left. `on_the_spot` must send a payment (`payment_required`) for the full amount (`full_only`) and has no `due_at`. No compliment after a DP (`has_dp`). `POST /event/bookings/{id}/cancel` `{reason, forfeit?}`: with a DP on it, 409 `has_dp` unless `forfeit` (Manajemen). Orders carry `paid`, `remaining`, `payments[]`; the list takes `status=dp`. The recap has one line per payment (`kind` DP/Pelunasan/Lunas/DP hangus, `remaining`) and splits each part over the classes by price.
