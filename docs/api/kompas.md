# Kompas API v1 — contract

This is the contract for **laksamana-office-vue**, the old laksamana-office if it migrates, and any other app.

- **Base URL:** `/api/v1/kompas`
- **Auth:** `Authorization: Bearer <token>`, obtained from `POST /api/v1/auth/login {login, pin}`. Several modules read kompas, so each endpoint states the modules it accepts.
- **Envelope:**
  - success: `{data, meta?}`
  - failure: `{error: {code, message, details?}}`
- **Money:** amounts in the blob may be JSON numbers or formatted strings (`"3.855.000"`). The server reads them the way the app's `num()` does: it keeps only digits and `-`.

Status: complete. The contract covers the **revenue core** (#28), the **void log and QRIS BRI matching** (#29), and **Investor Compass and Analytics** (#30).

## Screen → endpoint map (all five kompas-backed frontends)

**Cashier** (`deploy/cashier`, module cashier):

| Page | Endpoints |
|---|---|
| Report (Daily Report) | `GET/PUT /reports/{date}` |
| Kasir (per-cashier revenue rows of a day) | `GET/PUT /days/{date}` |
| Compliment | `GET/PUT /sections/compliments` |
| Piutang | `GET/PUT /sections/piutang` |
| Rokok, Rekap Rokok, Setelan Rokok | `GET/PUT /sections/rokok`, `/sections/rokok_items` |
| Void (Catatan Void) | `/voids`, `/voids/settings` |
| QRIS BRI, DP | `/bri` (DPs themselves: reservasi contract) |
| Akses (Kelola Akses) | `GET/PUT /cashier/access` — screens closed per crew member (below) |

**Finance › Omset** (`deploy/finance/omset`): Input Omset Harian and Breakdown Sumber Omset use `GET/PUT /days/{date}` (the breakdown lives in the day rows' `bd`); Report uses `/reports/{date}`; Compliment uses `/sections/compliments`; Piutang uses `/sections/piutang`; Akses uses `/sections/settings`. Employees and PICs use `/sections/employees`. Active DW cashiers are added to `employees.kasir` by the DW module (entries with `dwId`, see docs/api/dw.md).

**Finance › Kas Kecil** (the pages kompas serves): Pengaturan Target uses `PUT /targets`; Rekap Penjualan (MDR, actual received, POS ticks, deposits) uses `PUT /rekap` + `GET /state`; Void uses `/voids`; BRI uses `/bri`.

**Analytics** (`deploy/analytics`, module analytics): every page (ringkasan, tren, hari, menu, kategori, kunjungan, meja, talent, error, voidb, promo, event, marketing, konten, desain, unggah, pengaturan, akses) reads `GET /analytics`. Unggah writes `PUT /analytics`, and Akses writes `PUT /analytics/access`. The Void & Cancel page also reads `/voids`. Promo, event, marketing and konten comparisons use those modules' own contracts.

**Investor Compass** (`investor/`, module investor): Ringkasan, Dividen and Laporan use `/investor/summary` + `/investor/reports*`; Event and Promo use `/investor/agenda`.

**Other modules:** dashboards use `GET /daily`; Marketing › Performance uses `GET /omset-pic`; Marketing and Event › Performa use `GET /performa/{marketing|event}`.

## Granular parts of the blob

Legacy screens send the **whole** blob with `saveAll`, so a stale tab conflicts with everything. v1 edits one part at a time instead. Each part carries **its own version**, a hash of its content, so two people editing different days or different sections never conflict.

| Method | Path | Body | Part |
|---|---|---|---|
| GET / PUT | `/sections/{key}` | `{value}` (`null` removes it) | one top-level key of the blob: `compliments`, `piutang`, `rokok`, `rokok_items`, `employees`, `owners`, `settings`, … |
| GET / PUT | `/reports/{YYYY-MM-DD}` | `{value}` (`null` removes it) | one Daily Report (`reports[date]`: `pay`, `mdr`, `aktual`, `setor`, …) |
| GET / PUT | `/days/{YYYY-MM-DD}` | `{rows: [...]}` | all `daily` rows of that date, replaced together (each row is stamped with that `date`; the breakdown lives in `bd`) |

A PUT needs `If-Match: "<part version>"` → `428` / `409` with `details.current`. The response carries the new part `version`, plus `meta.blobVersion` (the blob's `updated_at`, which a legacy tab would see). Writes take the same `kompas_save` lock as `saveAll` and record the session user as `updated_by`.

## Endpoints

| Method | Path | Modules | Notes |
|---|---|---|---|
| GET | `/state` | kompas, finance or cashier | The whole omset blob (`daily[]`, `reports{}`, `rekap_setoran[]`, `employees{}`, `compliments[]`, `settings`, …). `meta.version` = `updated_at` (ms) + `ETag`; matching `If-None-Match` returns an empty `304 Not Modified`. |
| PUT | `/state` | kompas, finance or cashier | `{data: <the whole blob>}`. **Needs the version** (`If-Match` / `?version=`): a newer stored blob returns `409 version_conflict` with `{version, savedBy}`. The author is the session user. |
| PUT | `/targets` | kompas, finance or cashier | `{companyMonthlyTarget?, useWorkingDays?, workingDaysPerMonth?, target?: {picId: amount}}`. Patches only those fields; `workingDaysPerMonth` 0 becomes 26. → `{saved, ubah, hilang: [unknown PIC ids]}` |
| PUT | `/rekap` | kompas, finance or cashier | `{hari: {date: {setor?, mdr?, aktual?, mdrManual?, esb?}}, setoran?: {tambah?: [{tgl, tujuan?, catatan?, hari: [dates], jumlah?: {date: amount}}], hapus?: [id]}}`. See the rules below. → `{saved, ubah, hari, takDikenal, setoran}` |
| GET | `/daily?from&to` | kompas, finance or cashier | One row per day from the single daily map: `food, bev, lainnya, discount, service, tax, bill, compliment` plus the three conventions `net`, `tagihan`, `netSales` |
| GET | `/laporan-pdf?tanggal=` | kompas, finance or cashier | The Dashboard Omset daily figures as PDF (`Laporan-Omset-YYYY-MM-DD.pdf`). Empty `tanggal` = the latest date in `daily` (a back-filled day is still reported). `404 empty` when there is no daily data. |
| GET | `/omset-pic?from&to` | marketing or finance | Section B (marketing breakdown) per PIC: `diakui = amount + tax + service + open bill (only when ticked)`. `{dari, sampai, hariAda, hariIsi, pic[], total}` |
| GET | `/performa/{divisi}?from&to` | that division's module (`marketing` or `event`) | `{pic[], days[{date, omsetHari, bd}], comps[]}`: the raw inputs of `deploy/assets/performa-bonus.js`. `omsetHari` is the day's **tagihan**. Breakdown rows carry no `shift`; `comps` contains only the compliments that involve the division's PICs. |

**Versions.** The whole-blob PUT must send the version. The two narrow writes merge safely under the same `GET_LOCK('<db>:kompas_save')` and can never overwrite revenue, breakdowns or Daily Reports, so their version is **optional**. When sent, it is checked inside the lock (`409` when stale). Every write returns the new `meta.version`.

## Rekap Penjualan rules (server-side, as legacy)

- It writes only the panel's own marks: `setor`, `mdr`, `aktual`, `mdrManual`, `esb`. It **never** writes `pay`; POS and Actual belong to the Daily Report.
- The bank and group key lists are **closed**, plus the methods added in Pengaturan Cashier (section `cashier_payment_methods`: `[{k, n, nonaktif?}]`), each a group of its own with an MDR. An MDR, `aktual` or `mdrManual` value for an unknown bank is dropped. An unknown `esb` group is reported in `takDikenal`.
- For `aktual` and `mdrManual`, `""` or `null` **deletes** the value; it is not zero. `mdrManual` is clamped at ≥ 0.
- **Deposits:** the amount is computed by the server from each covered day's cash actual. A per-day `jumlah` is **capped at the day's remaining cash** (cash − what was already deposited; older deposits without `jumlah` count as full). A deposit worth 0 is refused. The per-day `setor` flag is recomputed from all deposits, with a 1-rupiah tolerance.

## The three revenue conventions

| | formula | used by |
|---|---|---|
| `net` | food + bev + lainnya − discount | Dashboard Omset |
| `tagihan` | net + service + tax | Rekap Penjualan, performa `omsetHari` |
| `netSales` | tagihan − compliment | CFO / investor reports |

All three come from the same daily map. Days that have only a compliment still appear.

## Catatan Void — `/voids` (module cashier or finance)

These are accountability records: **nothing is deleted**. A wrong entry is cancelled with a required reason and stays visible. The recorded name (`oleh`) is always the session user.

| Method | Path | Notes |
|---|---|---|
| GET | `/voids?from&to` | `{baris[], total, maks: 1500, setting}`, newest first. `total` is counted before the 1500 limit. `rinci: false` marks rows from before the subtotal/service/tax breakdown existed. |
| POST | `/voids` | One row: `{tgl, bill, item, penginput, salah, alasan, subtotal, service?, tax?}`. Or a whole bill in one transaction: `{tgl, bill, penginput, salah, alasan, service?, tax?, items: [{item, subtotal}]}`. The server **computes** `nominal = subtotal + service + tax`. Bill-level service and tax are split over the items by subtotal, **cumulatively**: the parts add up exactly and none is negative (if every subtotal is 0, the first item takes it all). Missing fields → `422` with `details.kurang` (field labels). Items without a name are dropped. → `201 {id, baru}` or `{n, ids}` |
| PUT | `/voids/{id}` | Edit one row (not once it is cancelled). **If-Match = the row's `diubah`** |
| POST | `/voids/{id}/cancel` | `{alasan}` (required). If-Match = `diubah` |
| GET / PUT | `/voids/settings` | `{tax, service}` percentages, 0–100 (defaults 10 / 5). PUT needs the **module admin** of cashier or finance, and If-Match = the setting's `diubah` (0 before the first save). |

## QRIS BRI matching — `/bri` (module cashier or finance)

| Method | Path | Notes |
|---|---|---|
| GET | `/bri?from&to` | `{baris[], total, maks: 2000, abai[], dipakai[]}`, oldest first, together with the DPs marked invalid. `dipakai[]` is every dpId held by any live row in **any month** (ids only; cancelled rows hold nothing; no `cara` filter), so a DP recorded in another month is not offered again as unrecorded |
| POST | `/bri/upload` | `{baris: [{tgl, jam, nominal, ket?, settle?, booking?}]}`, at most 3000 rows, in one transaction. The server builds the key `sidik = tgl\|jam\|nominal\|#k`, where `k` numbers identical transfers so they all survive. A re-upload updates only `ket`, `settle` and `booking`, **never the match**. Rows missing from the file are kept. Rows without a date or nominal are skipped and counted (`lewat`). → `{n, baru, lama, lewat}` |
| POST | `/bri` | A manual incoming fund that is not a reservation DP: `{tgl, jam?, nominal, ket}`, `ket` required. It is stored with `cara = bukan` and `sumber = manual`. `201` |
| POST | `/bri/match` | `{id, cara: cocok\|bukan\|lepas, resId, dpId, resNama?, resTgl?, catatan?}` or `{items: [...]}`. `cocok` needs `resId` and `dpId`, and **one DP can be held by only one live row**. `bukan` needs `catatan`. `lepas` clears the decision. A bulk call is **not** one transaction: each row stands alone and failures come back in `gagal[{id, sebab}]`. The response is `422` only when every row failed. No version is needed: the one-DP rule is enforced by the server. |
| POST | `/bri/{id}/cancel` | `{alasan}` (required). If-Match = the row's `diubah` |
| POST | `/bri/ignored` | `{dpId, resId?, nama?, tgl?, nominal?, alasan}`: marks a reservation DP as not a valid BRI fund; a reason is required. The DP itself (module reservasi) is not touched. |
| DELETE | `/bri/ignored/{dpId}` | Lifts the mark |

Validation failures keep the legacy Indonesian messages → `422 invalid_request` (with `details.kurang` or `details.gagal`).

## Cashier › Kelola Akses — `/cashier/access` (module cashier)

Which Cashier screens are closed for which crew member, as one document `{officeUserId: [screen keys]}`; a person with nothing closed is absent. Screen keys: `report piutang compliment voidb rokok rokokset rokokrekap kasir dp bri` (unknown keys are dropped; `akses` itself is admin-only and cannot be closed here). The module admin always sees everything.

| Method | Path | Notes |
|---|---|---|
| GET | `/cashier/access` | Every holder of module `cashier` (the menu needs it). `data` = the document, `meta.version` = its hash (also `ETag`). |
| PUT | `/cashier/access` | Module **admin** of cashier only (`403 forbidden`). Body `{"value": {…}}` = the complete document. `If-Match` (or `?version=`) = the version read; missing → `428 version_required`, stale → `409 version_conflict` with `details.current`. |

This hides screens in the app (menu and URL guard); the data endpoints they use stay open to every cashier holder. The document is stored in core (`kompas_akses_halaman`) whichever storage Kompas is on.

## POS cashier app — `/pos` (module pos)

The old POS kept orders in each browser's localStorage, so an order entered on
one cashier computer was invisible on another. The server is now the shared
copy every device polls; localStorage stays as the offline queue on the client.
Two tables of its own (`pos_order` + `pos_setting`); nothing else in kompas is
touched, so moving servers means moving just these two tables (backup on the
old server, restore on the new one). **NO DELETE**: a cancelled order stays
stored with status `batal`.

| Method | Path | Notes |
|---|---|---|
| GET | `/pos/orders?dari=` | Orders since `dari` (calendar year start when invalid) **plus every still-open order** of any date, plus the shared setting. `meta.version` = newest `updatedAt`, so a 15s poller can skip re-rendering when nothing changed. |
| POST | `/pos/orders` | Save **one** order `{order, base?}`. `base` = the version the client loaded (or If-Match / ?version=); a mismatched stored version → `409 version_conflict` with `details.server` (the stored row), so an offline device can never flip a paid order back to open. New id → `201`. |
| POST | `/pos/orders/{id}/void` | POS module admin only. `{alasan}` (3–160 characters) and the loaded row version via `If-Match`, `?version=`, or `base` are required. Changes an existing paid order to `void`, preserving its data and recording `voidAt`, `voidOleh`, `voidOlehId`, `voidSetuju`, and `voidAlasan`. Missing version → 428, stale version → 409 with `details.server`, missing order → 404. Generic saves cannot change a paid order to another status or alter a void: they answer `409 version_conflict` with `details.server`, so the client adopts the stored row and its queue moves on. Restore accepts `void` orders, so a backup keeps the void trail. |
| PUT | `/pos/setting` | Shared setting `{users, menu?, menuBaru?, sc?, pb1?}` → `{ts}`. **Module admin of pos only.** Stays valid: at least one active admin, SC/PB1 0–50, known keys only (printer settings are per computer and never sent). |
| GET | `/pos/backup` | Whole POS state as a backup file `{format: lm-pos-cadangan, versi, dibuat, orders, setting}`. |
| POST | `/pos/restore` | **ADD-ONLY** restore `{orders?, setting?}` → `{baru, ada, tolak, setting}` (`201`). An id already present is skipped, the setting installs only on an empty target — a re-uploaded old backup can never flip a paid order back to open. **Module admin of pos only.** At most 2000 orders per call. |

Legacy compat (`kompas-api-mysql/api.php`, session + module `pos` for all five,
reads included — the setting carries cashier PINs): `posList {dari?}`,
`posSimpan {order, base?}`, `posSetting {data}`, `posEkspor {}`, `posImpor
{orders?, setting?}`. Failures keep the legacy shape (`{ok: false, error,
konflik?, server?}`); the byte-compatible envelope wraps successes as
`{ok: true, data}`.

## Investor Compass — `/investor` (module investor)

Figures investors see are **already summed** from the single daily map: no staff names, no per-cashier breakdown, no receivables.

| Method | Path | Notes |
|---|---|---|
| GET | `/investor/summary` | Today, yesterday, this month (with the company target) and last month, in all three conventions, plus: `tahunan` (net sales per month, `null` = no data), `harian`, `labaRugi` (the CFO Profit & Loss lines this system knows, newest month first), `lapor` (the reports list), `dividen` (capital returns from Finance → Brankas: `{riwayat, total, modal, investor, per:[{nama, modal, kembali, kali, kepemilikan, terhubung}], semua, jumlahSemua, gagal}`. **Filtered per viewer on the server:** an investor admin, or a viewer whose Investor Compass role has Dividen = 2 (`/investor/settings`), gets every investor (`semua: true`, `jumlahSemua` = all records); anyone else only the records that are theirs (`semua: false`, `jumlahSemua: null`) — a record whose `akunId` is the viewer’s id, or a record without `akunId` whose name equals the viewer’s name (case and edge spaces ignored; a record with an `akunId` is never matched by name). `modal` per investor = `capital` + `tambahan[].amount`; `managementFee` = total of the management fee deposits and `managementFeeRiwayat[{tgl, nominal}]` (newest first); never who received it. **Per deposit visibility (3 Dec 2026):** the admin and management roles (and the module admin) get every deposit as `{id, tgl, nominal, tampil}` and the full total, with `managementFeeAtur: true`; anyone else gets only the deposits with `tampil` true, and `managementFee` / `managementFeeBagian` count only those. For a viewer with `semua: false`, `managementFeeBagian` = the fee split evenly over every investor record (else null), counted into their own dividend), `terakhir` and `adaData`. `meta.canUpload` = investor admin. |
| GET | `/investor/agenda` | Upcoming events from Marketing and Event (max 200, nearest first; events without a time go last in their day) and running or upcoming promos from BD (max 50, running first). Titles, dates and places only: no clients and no prices. Each event carries `kode` (`mkt`/`evt`) and `id` for `/investor/agenda/{kode}/{id}`. Since Dec 2026 only events that will happen are listed, the Radar rule (Marketing deal/confirmed/event done, Event approval/upcoming/event done), here and in `/investor/calendar`, so every listed event opens its detail. `gagal` names any module that could not be read. |
| GET | `/investor/calendar?dari=YYYY-MM-DD&sampai=YYYY-MM-DD` | Needs the `event` page. The Investor calendar (28 Nov 2026): Marketing + Event events in the range **including past days** (same fields as `agenda.event`), and `reservasi {YYYY-MM-DD: {jumlah, pax}}` = reservations per day that are not cancelled or no-show (no names, no money). `gagal` names a module that could not be read. At most 62 days; else `422 invalid_request` |
| GET | `/investor/agenda/{sumber}/{id}` | `sumber` = `mkt` or `evt` (the `kode` + `id` of an `agenda`/`calendar` event, Dec 2026). Needs the `eventdetail` page: the Radar detail (`/radar/agenda/{sumber}/{id}` shape, plus `bolehUang`). Level 1 = without money figures, level 2 = full, like a Radar admin. `404 not_found` when the event is gone or no longer scheduled in its module. |
| GET | `/investor/files/{key}` | Needs the `eventdetail` page. An attachment of a Marketing event, only when the detail above (at the viewer's level) lists it; streams the file. |
| GET | `/investor/entertainment?dari=YYYY-MM-DD&sampai=YYYY-MM-DD` | Needs the `hiburan` page. The daily MC / DJ / Band roster from Event › Talent Schedule (the Radar `hiburan[]` rows: `{id, tanggal, mulai, selesai, talent, kategori, status}`, cancelled ones left out) → `{hiburan, gagal}`. At most 62 days, else `422`. |
| GET | `/investor/settings` | Investor Compass settings (Nov 2026). `saya: {peran, admin, penerimaFee, tingkat{labarugi,dividen,fee,event,eventdetail,hiburan,promo,akses: 0|1|2}}`, `bawaan` (level per role), `peranList` (`investor`, `management`, `admin`; old `mitra`/`pengurus` read as `investor`/`management`), `halaman`. Defaults per role (28 Nov 2026): investor = everything except `fee`, no `akses`; management = everything, no `akses`; admin = everything + `akses` 2; `dividen` 1 = own record only, 2 = every investor (default 2 for every role); `eventdetail` (Dec 2026) 1 = event detail without money, 2 = full (default investor 0, management and admin 2; the module admin always 2); `hiburan` = the entertainment roster (default 1 for every role); the role admin may override any level per role and page (`matrix`). `admin` in `saya` = `akses` 2. The investor module admin is role admin. A seat in the fee composition always opens `fee`. `labarugi` is 1 for everyone (refresh is Analytics only). With `tingkat.akses >= 1`: `matrix {role: {page: level}}` (diff from `bawaan`) and `roles {userId: role}` (default `investor`). Role admin only: `fee {penerima: [{akunId, nama, persen}]}`. `meta.version` |
| PUT | `/investor/settings` | **Role admin** (or the investor module admin), `If-Match` = version. Body `{matrix?, roles?, fee?}`, each replaces its whole part; unknown roles/pages are dropped. `fee.penerima`: distinct `akunId`, `persen` > 0, sum 100. Errors `422 invalid_request`, `409 version_conflict`, `428 version_required`. Stored in `storage/app/private/investor/setelan.json` |
| GET | `/investor/management-fee?sumber=fee\|slot\|gabung` | Needs the `fee` page (a seat in either composition opens it). `fee` (default): deposits from Finance → Brankas (returns with `jenis: management_fee` and every return on the `management-fee` record). `slot` (4 Dec 2026): the dividends of the 2-slot record (settings `slot.recordId`, else the record named "Laksamana Indonesia Nusantara"), split by the `slot` composition. `gabung`: both together. → `{sumber, total, totalFee, totalSlot, perBulan{YYYY-MM: n}, riwayat[{tgl, nominal, sumber: fee\|slot}], saya, penerima[], slot: {recordId, nama, kepemilikan} \| null, balikModal, gagal}`; a person = `{akunId, nama, persen (null for gabung), persenFee, persenSlot, nominalFee, nominalSlot, nominal}`. `balikModal` always counts the management fee share only. |
| — | settings `slot` | `GET /investor/settings` gives the admin `slot {recordId, penerima[]}` and `slotPilihan[{id, nama, kepemilikan}]` (Brankas records); `PUT /investor/settings {slot: {recordId, penerima}}` validates like `fee` (distinct accounts, > 0%, sum 100%). |
| PUT | `/investor/management-fee/{id}/tampil` | Admin and management roles (or the module admin). Body `{tampil: bool}`: show or hide one management fee deposit (`id` from `managementFeeRiwayat`) from plain investors. Stored in the investor settings (`feeSembunyi`), so `meta.version` of `/investor/settings` changes. The id hashes record + date + amount (+ the n-th identical deposit); Finance editing a hidden deposit's date or amount makes it visible again. → `{id, tampil}` |
| GET | `/investor/reports` | `{bulan: {balance\|ledger: {nama, ukuran, at, oleh}}}` |
| GET | `/investor/reports/{YYYY-MM}/{balance\|ledger}` | The PDF (binary) |
| PUT | `/investor/reports/{YYYY-MM}/{balance\|ledger}` | **Investor admin.** `{dataBase64, fileName?}`: must be a PDF (checked by its content) of at most 12 MB. Replaces that month's report; the old file is removed only after the new one is written. |
| DELETE | `/investor/reports/{YYYY-MM}/{balance\|ledger}` | **Investor admin** |

## Analytics — `/analytics` (module analytics)

| Method | Path | Notes |
|---|---|---|
| GET | `/analytics` | `{data: {laporan, setting, …}, akses, peran, ts}`: summaries of the uploaded POS reports plus the page × role matrix. `meta.version` = `ts`; `meta.accessVersion` = hash of matrix + roles |
| PUT | `/analytics` | `{data}` replaces the whole analytics state. **If-Match = version**, checked and written under one row lock (`409` with the current `version` when stale) |
| PUT | `/analytics/access` | **Analytics admin.** `{matrix?, roles?}`: each one given replaces its whole map (`tingkat` is clamped to 0–2). If-Match = `accessVersion` |

### POS ESB — `/esb/sales` (module analytics, cashier or kompas)

| Method | Path | Notes |
|---|---|---|
| GET | `/esb/sales?dari=YYYY-MM-DD&sampai=YYYY-MM-DD&page=N` | ONE page of raw ESB bills (port of `esbHalaman`): `{bills, page, pageCount, totalCount, perPage}`. Counts come from the `X-Pagination-*` headers or the body meta; not found = `null` (stop at the first empty page). The client loops the pages (a month is ~270) and parses the bills itself; nothing is written. The ESB token is server config (`ESB_TOKEN`, optional `ESB_URL`) and never returned. Errors: `503 esb_not_configured`, `422 invalid_request` (date / page), `502 esb_token_rejected` (ESB said 401/403: replace the token, do not retry), `502 esb_error` |

### ESB Core P&L — `/esb/profit-loss` (module analytics)

| Method | Path | Notes |
|---|---|---|
| GET | `/esb/profit-loss?year=YYYY[&branchIDs[]=N][&areaIDs[]=N]` | ESB Core `GET /report/profit-loss/month-to-month`, reshaped to `{year, periods[], sections{sales,discounts,cogs,operationalExpenses,depreciationAmortizationExpenses,otherExpenses,interests,taxes: {total, periods{key: n}, accounts[{account, description, total, periods}]}}, ringkasan{total, perPeriode{key}}}`. `ringkasan` = `{penjualanBersih, danaKeluar (HPP + operasional), hpp, operasional, ebitda (penjualan bersih − dana keluar), depresiasi (non-cash, apart), ebit}`. Server logs in with `ESB_CORE_USERNAME`/`ESB_CORE_PASSWORD` (optional `ESB_CORE_URL`, default production) and caches the JWT 30 min; never returned. Errors: `503 esb_not_configured`, `422 invalid_request`, `502 esb_login_failed`, `502 esb_token_rejected`, `502 esb_error` |
| GET | `/esb/profit-loss/saved?year=YYYY` | Module analytics, or module investor with `labarugi` ≥ 1. Refresh: module analytics only. The report saved by the last successful Refresh, never calls ESB: `{laporan (same shape as above) \| null, diambil (ISO time) \| null, oleh, riwayat[{waktu, oleh, ok, pesan?}]}` (newest first, max 20). Stored in `storage/app/private/esb-profit-loss/<year>.json`. Error: `422 invalid_request` |
| POST | `/esb/profit-loss/refresh` body `{year}` | Asks ESB again (same errors as GET). Success: saves the report and returns the `saved` shape. Every ESB attempt, also a failed one, is logged in `riwayat` with the acting user's name; a failure keeps the last good report |

## Errors

| Status | code |
|---|---|
| 401 | `unauthenticated` |
| 403 | `module_not_granted` |
| 409 | `version_conflict` |
| 422 | `validation_failed`, `invalid_request` (legacy messages, e.g. `Setoran bernilai nol — tidak ada uang yang berpindah`) |
| 428 | `version_required` |
