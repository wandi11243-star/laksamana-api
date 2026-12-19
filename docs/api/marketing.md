# Marketing API v1 — contract

This is the contract for **laksamana-office-vue**, the old laksamana-office if it migrates, and any other app.

- **Base URL:** `/api/v1/marketing`
- **Auth:** `Authorization: Bearer <token>`, obtained from `POST /api/v1/auth/login {login, pin}`. The account must have module `marketing`.
- **Envelope:**
  - success: `{data, meta?}`
  - failure: `{error: {code, message, details?}}`
- **Fields:** record fields are the laksamana-office app fields (`nama`, `mktPIC`, `tanggal`, …) as stored in each row's JSON. No renaming, so screens built for the old app map 1:1.

## Screen → endpoint map

| Screen (laksamana-office `NAV_DEF`) | Endpoints |
|---|---|
| Dashboard, Kalender, Reporting | `GET /state`, or `GET /events?from&to`, `GET /clients`, `GET /followups`. Aggregation happens client-side, as in the old app. |
| Database Client (CRM) | `/clients`, `/followups` |
| Sales Pipeline & Event, Event Brief & Quotation, Task Divisi, Invoice & Payment | `/events`. Brief, quotation (`detail`), tasks and `payments[]` live **inside the event record**. |
| Reservasi VIP | `/vip` |
| Request Design & Video | `/design-requests` (Marketing's side: create/update/delete stay `module:marketing`), plus `GET /design-queue`, `GET /design-requests/{id}`, `PUT /design-requests/{id}/progress`, `PUT /design-options` (Konten's production side, open to `marketing|konten` — see below) |
| Template Task | `/task-templates`, `/task-categories`, `/categories` |
| Approval Flow | `/approvals` |
| Log Activity (was Timeline & Audit Log) | `GET /activities` (newest first; `limit`, or `page` + `perPage` ≤ 100 → one page + `meta.total/page/perPage`), `POST /activities` |
| Notification Center | `/notifications` |
| Pegawai & Akses, User Management | `/staff`, `/users` (module roster); Office accounts come from `/api/v1/account/*` |
| Database Menu, Menu Kalkulator | `documents/menuDb`, `documents/fbFormats`, `documents/fbSubs`, `documents/kalkHistori` (named calculator history) |
| Katalog | `documents/katalog` |
| Pengaturan | `documents/settings`, `documents/baseline`; role matrix in `documents/rolePerms`, `documents/roleNav`, `documents/roleAcc` |
| Purchase Order | bd module (not in marketing) |
| Performa Omset & Bonus | kompas module (not in marketing) |
| Invoice/Kwitansi numbering | finance module (not in marketing) |

The server enforces module access. The in-module role matrix (`rolePerms`, `roleNav`) is data the UI applies, exactly as the old app does.

## Records

Resources: `clients`, `events`, `followups`, `approvals`, `users`, `staff`, `task-templates`, `task-categories`, `categories`, `notifications`, `vip`, `design-requests`.

| Method | Path | Notes |
|---|---|---|
| GET | `/{resource}` | Filters: `from`, `to` (on `tanggal`), `status`, `pic` (`mktPIC`), `clientId`, `eventId`, `updatedSince` (ms), `q` (free text), `page`, `perPage` (≤1000, default 100). Returns `meta.total`. |
| GET | `/{resource}/{id}` | `meta.version` and the `ETag` header hold the version. |
| POST | `/{resource}` | Body = the record (object). `id` is optional; the server generates `<prefix>_xxxxxxx` if omitted. Returns 201 + version. A duplicate id returns 409 `already_exists`. |
| PUT | `/{resource}/{id}` | Replaces the whole record. Needs `If-Match: "<version>"` or `"version"` in the body. |
| PATCH | `/{resource}/{id}` | Merges top-level fields into the record. Same version rule as PUT. |
| DELETE | `/{resource}/{id}` | Same version rule (`If-Match` or `?version=`). |

### Versions and conflicts

- **What a version is.** A record's version is its `updatedAt` (ms). A successful write stamps `max(now, previous + 1)`.
- **Missing version.** A write without a version returns 428 `version_required`.
- **Stale version.** Returns 409 `version_conflict`, with the current record in `error.details.current`. The exception: if what you sent is **identical in content** to the stored record, the write is a no-op success.
- **Shared with the old app.** These rules are the same guards the old app's `saveAll` uses (see `App\Support\RowSync`), under the same `mkt_save` lock. A v1 client and an old laksamana-office tab therefore never silently overwrite each other, and a version returned by v1 is a valid `baseUpdatedAt` for the old app.
- **Audit trail.** Every write appends a timeline entry (`<Label> ditambah/diubah/dihapus (API)`, `by` = the logged-in user).

## Documents (settings)

Documents: `settings`, `baseline`, `rolePerms`, `roleNav`, `menuDb`, `katalog`, `fbFormats`, `fbSubs`, `roleAcc`, `kalkHistori` (the Menu Kalkulator named history, stored as legacy `extra:kalkHistori`).

- `GET /documents/{doc}` returns `data` = the value, and `meta.version` = its content hash.
- `PUT /documents/{doc}` with `If-Match: "<hash>"`. The body is the whole new value. A stale hash returns 409.

## Read models

| Method | Path | Returns |
|---|---|---|
| GET | `/state` | The full state in one call (same as the old `getAll`), **except design-request photos**: each `designreqs[].refs[]` with `t:"img"` comes as a stub `{t, n, dipangkas: true}` without `v` (#341 — three requests were 77% of the answer). Fetch the photos with `GET /design-requests/{id}`. `meta.version` = `_versi`. |
| GET | `/events-on/{YYYY-MM-DD}` | Deal/Event Done events that day (multi-day events included, with `hari`/`totalHari`), plus Assisted VIP rows, plus `settings{serviceCharge, pb1}`. |
| GET | `/agenda-range?dari=&sampai=` | Deal/Event Done acara + Assisted VIP in a date range, for the BD calendar. **Open to `marketing` and `bd`**. Calendar fields only, no money: `{items: [{id, judul, tanggal, selesai, jenis: 'acara'\|'vip'}], dari, sampai}`. |
| GET | `/calendar-range?dari=&sampai=` | The Marketing band of the Event calendar (Kalender Event). **Open to `marketing` and `event`**. Calendar fields only, no money: `{items: [{id, nama, tanggal, tanggalSelesai, status, pax, clientId, client}], dari, sampai, penuh}`. A `marketing` holder gets every pipeline status and the client (`penuh: true`). An account with `event` only gets **Deal / Event Done** acara, without `clientId`/`client` (`penuh: false`): a lead or quotation stays Marketing's own. Multi-day events included (60-day look-back, then overlapped). |
| GET | `/events/{id}/purchase` | Bought Prasmanan menus of one event (Dec 2026): `{batchId: "EVT-<id>", menu: [{id, nama, satuan, jenis}], baris: [{nomorOrder, item, qty, unit, tglDatang, note, kedatangan, status, tim, pic, waktu}]}`. `menu` = the active Prasmanan recipes HPP marks bought (`PUT /stock/hpp/recipes/{id}/dibeli`); `baris` = this event's lines in Stock Monitor Order. `404` for an unknown event. |
| PUT | `/events/{id}/purchase` | Body `{tglDatang: "YYYY-MM-DD", items: [{item, qty > 0, unit?, note?}]}` (at most 60). The event's ONE batch `EVT-<id>` ("Event · <event name>") follows the list: new names are inserted (`tim` Kitchen for food, Bar for drinks), untouched lines (no `kedatangan`, still Aktif) get the new qty/unit/date/note or are deleted when left out, lines Purchasing already handled never change (`terkunci`). `item` must be a bought menu (case-insensitive; stored with HPP's spelling), else `422`. Same name twice = one line, qty added. Returns `{batchId, dibuat, diubah, dihapus, terkunci: [item], baris}`. Purchasing gets the usual "Order baru" push. The batch never shows in `GET /stock/orders/batches` and cannot be joined by `POST /stock/orders/batches`. |
| GET | `/dp?from=&to=` | Event payments and VIP DP proofs, **filtered by event date**, plus `vipTerkunci` and the `luar` (outside-range) summary. **Open to `marketing`, `reservasi`, `cashier` and `finance`** (G-15): it feeds the DP Event tab of the Dana Masuk page. It returns payments only — no CRM, pipeline or invoice — which is why it may be wider than the rest of this contract. |

## Design queue (shared with Konten)

Konten's production crew reads and finishes Marketing's design requests: the old
Konten page called the legacy `designReqs`/`designReq`/`designReqSet`/`designReqOpsi`
actions, which had no module gate. These four routes are **open to `marketing|konten`**
(G-16). Creating, replacing or deleting design requests stays `module:marketing`
(the generic `/{resource}` routes).

| Method | Path | Returns |
|---|---|---|
| GET | `/design-queue?active=1` | Design requests without reference images, including progress. |
| GET | `/design-requests/{id}` | One request INCLUDING reference images, plus `status`/`picDone`. 404 when unknown. |
| PUT | `/design-requests/{id}/progress` | Body `{status: done\|todo, picNama?}`. Marks one request done / reopened; touches only the progress blob. |
| PUT | `/design-options` | Konten mirrors its brand/crew/platform lists here (`{brands, pics, platforms}`). An empty push is ignored, never wipes the stored list. |

## Files

| Method | Path | Notes |
|---|---|---|
| POST | `/files` | Multipart `file`, or JSON `{dataBase64, mimeType, fileName}`. ≤40 MB: images, PDF, Word, Excel. `arsip: true` stores an archive document (VIP `lampiran[]`, `penawaran.lampiran[]`) as `ar_…` in `receipts_arsip/`, which no clean-up touches. Returns 201 `{key, name, url}`. |
| POST | `/files/chunks` | `{uploadId, seq, last, dataBase64, mimeType, fileName, arsip?}`. Send ~2 MB per chunk; the last chunk returns `{key, name}`. |
| GET | `/files/{key}` | Streams the file. |

Store the returned `key` inside the record (e.g. `{key, name}` in `detail.attachFiles`). Files that no record references are moved to the trash after 7 days. `marketing:jaga-berkas` (daily 02:00 WIB) touches every file still in use and moves it back from the trash, because the old office's own clean-up does not know VIP proofs or `/marketing/files/…` URLs.

## Design-request photos in writes (#341)

`POST`/`PUT`/`PATCH /design-requests…` accept the stubs that `/state` sends. A stub
(`dipangkas: true`, or an image ref without `v`) is replaced by the stored photo — matched
by name, then by position among the photos — so saving a row taken from `/state` never
wipes its photos. A stub with no stored photo to match is dropped, never stored empty.
Leaving a photo out of `refs` still removes it. The legacy `getAll` is unchanged.
