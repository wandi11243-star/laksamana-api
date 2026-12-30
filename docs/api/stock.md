# Stock API v1 — contract

This is the contract for **laksamana-office-vue**, the old laksamana-office if it migrates, and any other app. It grows per porting issue; this page covers **part 1 (#34): products, vendors, orders and Stock Today**, **part 2 (#35): Central Kitchen, the Usage Panel (usage, waste, handovers, opname) and the activity log**, **part 3 (#36): HPP & Resep** and **part 4 (#37): the two crew lists, Akses Halaman settings and the training archive**. All four are done — the v1 surface of this module is complete.

- **Base URL:** `/api/v1/stock`
- **Auth:** `Authorization: Bearer <token>` from `POST /api/v1/auth/login {login, pin}`.
- **Modul:** one Backend serves several Panels. Reads need any of `ordering`, `purchasing`, `hpp`, `usage` (the Usage Panel records need `usage`). Writes follow who does them in the old Panels (tables below). Exception: the vendor GETs also admit `bd` and `brankas` (Products & vendors table).
- **Envelope:** success `{data, meta?}`, failure `{error: {code, message, details?}}`.
- **Fields:** records are the app's own objects (`utama`, `cadangan`, `satuan`, `tglDatang`, `kedatangan`, …), the same shape the old endpoints return, plus `nama` on products and vendors (the key of the legacy maps). Bodies are read raw: an empty string stays `""`.
- **Versions:** the stock tables have no version column, so every record's `version` is a hash of what is stored (any write through v1 or the old endpoints changes it). Send it as `If-Match` (or `?version=`); stale ⇒ `409 version_conflict` with `details.current`.

## Screen → endpoint map

| Panel / screen | Endpoints |
|---|---|
| Ordering › Form Order (belanja & Central Kitchen tab) | `GET /products`, `GET /orders/batches?tim=&tgl=` (joinable batches), `POST /orders/batches` |
| Ordering › Check-in Penerimaan | `GET /orders?batchId=` / `?tim=&status=Aktif`, `PATCH /orders/{nomor}` (`kedatangan`, `catatanAktual`) |
| Ordering › edit / delete a pending line | `PATCH /orders/{nomor}` (`qty`, `unit`), `DELETE /orders/{nomor}` |
| Ordering & Purchasing › Stock Today (xlsx upload, forecasting) | `GET /stock-today`, `PUT /stock-today` |
| Purchasing › Monitor Order | `GET /orders`, `POST /orders/archive`, `POST /orders/unarchive`, `PATCH /orders/{nomor}` (`tglJemput`, `status`), `GET` / `POST /vendor-wa` |
| Purchasing › Barang Online / Selesai Dijemput | `PATCH /orders/{nomor}` (`kedatangan`, `tglTerima`, `catatanTerima`) |
| Purchasing › Database Vendor | `GET/POST /vendors`, `PATCH/DELETE /vendors/{nama}`, `POST /vendors-import` |
| Purchasing › Database Barang (and the HPP ingredient editor) | `GET/POST /products`, `PATCH/DELETE /products/{nama}`, `POST /products-import` |
| Dashboard counters | `GET /orders/stats` |
| Purchasing › Central Kitchen (stock, movements, manual produksi / penyesuaian / rusak) | `GET /ck/balance`, `GET /ck/movements`, `POST /ck/movements`, `PATCH/DELETE /ck/movements/{id}` |
| Ordering › Kirim ke CK (outlet → CK) | `POST /ck/deliveries` |
| Ordering & Purchasing › every change they log | `POST /logs` |
| Purchasing › Log Aktivitas (admin) | `GET /logs` |
| Pemakaian › Daily SO | `GET/POST /opname`, `GET/PATCH/DELETE /opname/{id}` |
| Pemakaian › Pemakaian Bahan (Catat / Report) | `GET/POST /usage`, `GET/PATCH/DELETE /usage/{id}` (`status` is a PATCH field) |
| Pemakaian › Waste Produk (Catat / Report, photo) | `GET/POST /waste`, `GET/PATCH/DELETE /waste/{id}`, `GET /waste/{id}/photo` |
| Pemakaian › Serah Terima (Catat / Report, photo) | `GET/POST /handovers`, `GET/PATCH/DELETE /handovers/{id}`, `GET /handovers/{id}/photo` |
| HPP › Dashboard, Kalkulator (computed by the client) | `GET /hpp/ingredients`, `GET /hpp/recipes`, `GET /hpp/settings` |
| HPP › Bahan & Harga, Barang Floor | `GET/POST /hpp/ingredients`, `GET/PATCH/DELETE /hpp/ingredients/{nama}`, `POST /hpp/ingredients-import`, `POST /hpp/ingredients-merge`, `POST /hpp/pull-products`, `POST /hpp/remove-shadows`, `POST /hpp/align-names` |
| HPP › Daftar Resep | `GET/POST /hpp/recipes`, `GET/PATCH/DELETE /hpp/recipes/{id}`, `POST /hpp/recipes-import` |
| HPP › Pemakaian & Selisih | `GET/PATCH /hpp/usage/{YYYY-MM}` |
| HPP › Pengaturan | `GET/PATCH /hpp/settings` |
| HPP › first move from Excel (empty tables only) | `POST /hpp/import` (HPP admins) |
| Resep (kitchen & bar crew, read-only) | `GET /hpp/resep-kru` (Modul `tree` or `hpp`; quantities only, no price; Tim Bar → drinks, Tim Kitchen → food) |
| Purchasing › Kelola Akses (crew) | `GET/POST /users`, `GET/PATCH/DELETE /users/{id}` (purchasing admins) |
| Ordering › Kelola Akses (kitchen crew, roster seed) | `GET/POST /ordering-users`, `PATCH/DELETE /ordering-users/{id}`, `POST /ordering-users-import` (ordering admins) |
| Ordering › Data Forecast › Unggah Data Latih (training archive) | `GET /training`, `POST /training`, `GET /training/{usage\|sales_detail}`, `GET /training/{target}/{name}` (ordering admins) |
| Ordering & Purchasing › Akses Halaman | `GET/PUT /settings/{ordering\|purchasing}` (admins of that Modul) |

## Products & vendors

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/products`, `/vendors` | any | All, sorted by name. `meta.versions` = `{nama: version}`. Every optional field is normalised (products: `cadangan`, `satuan`, `kategori`, `area` (list), `aktif` (default true), `satuanDasar`, `isi`, `sumber`, `packIsi`, `packSatuan`, `diOutlet`, `satuanTampil` (CK goods only, else `''`); vendors: `whatsapp`, `perluJadwalJemput`, `tutupHari` (0 Sunday … 6 Saturday), `penerima`, `bank`, `norek`). |
| GET | `/products?page=&per_page=`, `/vendors?page=&per_page=` | any | **Opt-in paging** (Database & Vendor, Dec 2026). With `page` or `per_page` (max 100) the answer is one page and `meta` = `{total, page, per_page, versions}` (versions of that page only; a page past the end is clamped to the last). Optional: `q` (products: name; vendors: name, WhatsApp, penerima, case-insensitive), `urut` = a record field to sort the whole list by (natural, case-insensitive; lists joined; vendors also take `jumlahBahan`) with `arah` `asc`/`desc`. Products: `sumber` = `vendor`/`ck`/`both`/`bar` (`vendor` = empty or unknown source), and `meta.per_sumber` = counts per source after `q`, before `sumber`. Vendors: `meta.jumlah_bahan` = `{nama: n}` for the page — products naming the vendor as main or backup. Without `page`/`per_page` nothing changes. |
| GET | `/products/{nama}`, `/vendors/{nama}` | any | One record + version. |
| GET | `/vendors`, `/vendors/{nama}` | any, plus `bd`, `brankas`, `finance` | The SAME vendor records through wider-gated literal routes (BD's PO Vendor column, Brankas' and Kas Kecil's payee name + account number — as against the ungated legacy `vendors.php`). Nothing else opens: products and every other stock read stay stock-only, all vendor writes stay `purchasing`. |
| POST | `/products` | purchasing, hpp | Body = the record with `nama`. `201`, `meta.report` may carry `hppBaru: true` (a zero-priced HPP ingredient was created). `409 already_exists` when the name is taken (case-insensitive). |
| PATCH | `/products/{nama}` | purchasing, hpp | Only the fields sent change (the legacy preserve-if-null rule). `nama` different from the URL **renames**; the rename follows into HPP & Resep (`meta.report.hpp` = `{bahan, resep, pakai, lewat}`). `409 already_exists` when the new name is taken. Version required. |
| DELETE | `/products/{nama}` | purchasing, hpp | Version required. |
| POST | `/products-import` | purchasing, hpp | `{rows:[{nama, …}]}` upsert by name, nothing deleted, never renames. → `{baru, diubah, dilewati, galat}`. |
| POST / PATCH / DELETE | `/vendors…`, `/vendors-import` | purchasing | Same rules. Renaming a vendor does not touch products that name it (free text, as legacy). |

The server keeps the product rules of the old backend: Central Kitchen goods (`sumber: 'ck'`) get their units forced to `[Pack, packSatuan]`; `both` and `bar` (Vendor & Gudang Bar) goods get them added and are always `diOutlet`; `isi` keeps positive numbers only and needs `satuanDasar`; units that have a size join the unit list; `caraBeli` is `''`, `online` or `jemput`. `satuanTampil` names the good's stock on screen and only lives on warehouse goods (`ck`/`both`/`bar`): saving it on any other good stores `''`, and leaving it out of a PATCH keeps the old value (the preserve-if-null rule).

## Orders

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/orders` | any | Ordered by `rowIndex`. Filters (exact): `status`, `tim`, `batchId`, `tglDatang`, `kedatangan`, `item`; `from`/`to` on `tglDatang`; `waktuDari`/`waktuSampai` (YYYY-MM-DD, inclusive) on the submit time `timestamp`. `meta.versions` = `{nomorOrder: version}`. Optional server-side paging: `page` (min 1, default 1) + `per_page` (min 1, max 100, default 50). Without both params every row is returned (Monitor Order + legacy compat). With either param only that page is returned and `meta` adds `total` (all matching rows), `page`, `per_page`; `versions` covers the page only. |
| GET | `/orders/{nomorOrder}` | any | One order + version. |
| GET | `/orders/batches?tim=&tgl=` | any | Batches still joinable (nothing arrived yet), archived ones included with `terarsip: true`. Never an `EVT-*` batch (a Marketing event's bought menus, `/event-snacks`); joining one answers `409 batch_not_found`. |
| GET | `/orders/stats` | any | `{orders, vendors, products, users, orders_aktif, env, db}` |
| GET | `/event-snacks?dari=&sampai=` | purchasing (Monitor Order) | Monitor Order › Event (Dec 2026). Default today .. +45 days, at most 120. `{menu: [{id, nama, satuan, jenis, vendor}], events: [{id, nama, tanggal, pax, picName, menuFinal, barMenu}], orders: {eventId: [line]}, vendorTerakhir: {lower-case item: vendor}}`, `meta.hariIni`. Events = Marketing Deal events starting in the range, menu tables only (no money, no client); empty while HPP marks no bought menu. The client finds the bought rows and their confirmation. |
| POST | `/event-snacks/{eventId}/order` | purchasing (Monitor Order) | `{items: [{item, qty > 0, unit?, note?, vendor?, konfirm?}]}` (1–60). Upsert into the event's ONE batch `EVT-<id>` ("Event · <event name>"), arrival = the event date, `tim` Kitchen (food) / Bar (drink), `pic` = the acting user. A line still untouched (no `kedatangan`, Aktif) takes the new qty/unit/note/vendor; a handled one never changes (`terkunci`). Lines are never deleted here. `item` must be a bought menu, else `422`. The line's `data` keeps `vendor` (overrides the product's main vendor in Monitor Order) and `konfirmMkt`. `200` `{batchId, dibuat, diubah, terkunci, baris}`; new lines send the usual "Order baru" push. |
| GET | `/vendor-wa` | purchasing (Monitor Order) | `{siap, uji}`: is the Purchasing WhatsApp number connected; `uji` = test mode (every message goes to one test number). |
| POST | `/vendor-wa` | purchasing (Monitor Order) | Monitor Order › Order (Dec 2026): one vendor, one arrival date, one WhatsApp message from the Purchasing number (GOWA device `GOWA_DEVICE_PURCHASING`). `{vendor, items: [{nomorOrder, qty > 0, version}] (1–100), tglJemput?, pratinjau?, paksa?, sudahMasuk?}`. The text is written here from Database › Format chat (`templates.gabungan`) or the built-in one; `pratinjau: true` only answers `{teks, nomor}`. Sent = the lines take the new `qty`, `vendor` (and `tglJemput`), become `Arsip`, and `data.kirimWa = {status, vendor, qty, unit, oleh, at, pesan}` records it. `qty` is what THIS message orders: a line whose quantity rose after an earlier send (`qty` > `kirimWa.qty`, same unit) keeps the earlier part and adds to it; otherwise it replaces the line's quantity. `200` `{status: 'terkirim', id, vendor, nomor, jumlah, teks, uji}`. No answer from WhatsApp = `status: 'ragu'`: maybe sent, the lines stay Aktif with `kirimWa.status = ragu`, and sending them again needs `paksa: true` (else `409 kirim_ragu`); `sudahMasuk: true` closes them as sent without a second message, after someone saw it in the chat. Certainly not sent = `502 wa_gagal`, nothing changes. `409 version_conflict` (a line changed or left the queue), `409 sedang_dikirim`, `422 validation_failed` (unknown vendor, no valid number, mixed dates, pickup date missing for a `perluJadwalJemput` vendor). |
| POST | `/vendor-wa/laporan` | purchasing (Monitor Order) | `{ids: [id of each send]}` (1–100). One recap to the Purchasing WhatsApp group (`GOWA_GRUP_PURCHASING`, empty = off): who sent, the vendors, arrival dates and lines; unsure sends are listed apart. Only the caller's own sends, each once. `{dilaporkan}` = sends reported. `502 wa_gagal` = not sent, may be asked again. |
| POST | `/orders/batches` | ordering, purchasing | `{orders:[{item, qty, unit, note, tglDatang}], batchId?, batchName?, tim?}`. No `batchId` = a new batch (id and order numbers made by the server, in WIB). With `batchId` = join: the batch's arrival date wins, and the same item + unit is added to the existing line (which goes back to Aktif). `pic` is **the acting user's name**. `201` → `{created, merged, batchId, batchName, orders, mergedItems}`. A batch named **`Gudang Bar`** skips Check-in: every row of the batch is set `Datang` (actual = requested) + `Arsip` at once and the Gudang Bar stock drops, reported as `langsung: {diterima, ck}` (a failing stock sync never fails the request). `409 batch_not_found` when the batch is gone. |
| PATCH | `/orders/{nomorOrder}` | ordering, purchasing | Any of: `qty`; `unit` (non-empty; v1 only — Check-in changes the unit when goods came in another one); a `qty`/`unit` change on a warehouse order already marked `Datang` re-writes its stock-out (`meta.ck`); `kedatangan` (+ `catatanAktual`, `tglTerima` YYYY-MM-DD, `catatanTerima` ≤ 300 chars) — a Central Kitchen order marked `Datang` writes the CK stock-out, cancelling removes it (`meta.ck`); `tglJemput` (YYYY-MM-DD or `''`); `status` (`Aktif`/`Arsip`). Version required. |
| DELETE | `/orders/{nomorOrder}` | ordering, purchasing | A real delete (the Ordering delete button). Version required. |
| POST | `/orders/archive`, `/orders/unarchive` | purchasing | `{orderIds:[…]}` → `{updated}` |
| POST | `/orders/import` | purchasing | Migration tool: keeps numbers, row indexes and statuses; idempotent by `nomorOrder`. |

## Approval Order (ACC Head)

A shopping order made by a **member** of a division that has a head (Kitchen / Bar / Floor) waits for that head before it reaches Purchasing (old backend `lib_stock_acc.php`, 3 Nov 2026). Only the shopping form asks for it: send **`accHead: true`** on `POST /orders/batches`. The member's division is read from the account's keterangan, heads from the Jadwal head list. Orders by the head itself, by an Ordering admin, or by someone without a division go straight in. **Fails open**: no session, no head list, or no `order_acc` table (the old backend creates it; this API never runs DDL, and core has none) = the order goes in as before. A held submission answers `201` → `{menungguAcc: true, accId, divisi, created: 0, merged: 0, jumlah}`; the orders are born only on approval, through the same batch submit (joining `batchId` when it still exists, else a new batch).

**Push** (`StockNotif`, owner Dec 2026): a held submission pings the heads of its division(s) ("Order menunggu ACC · Kitchen", opens `/stock/ordering/acc`; the requester is left out). Purchasing hears nothing until the head approves; the approval's batch submit then sends the usual "Order baru" to every active `purchasing` holder. A push failure never fails the order.

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/approvals` | ordering, purchasing | `{head, admin, tersedia, menunggu, riwayat, milik}`. `menunggu`: waiting requests of the divisions the caller heads (admin: all). `riwayat`: decided ones of those divisions, newest decision first (≤ 200). `milik`: the caller's own requests (≤ 50). Window: waiting ones plus the last 60 days. Request: `{id, waktu, pemohonId, pemohon, divisi[], tim, tglDatang, status (menunggu\|diproses\|disetujui\|ditolak\|dibatalkan), putusOleh, putusAt, alasan, orders[{item, qty, unit, note, tglDatang, pic}], batchId, batchName, hasil, ordersAcc}` (`ordersAcc` = what was approved, for "5 → 3"; its `unit` may differ from the requested one). |
| POST | `/approvals/{id}/decision` | ordering, purchasing | `{keputusan: "setuju"\|"tolak", alasan?, orders?: [{qty?, unit?}]}`. Head of the request's division or an Ordering admin, else `403`. Rejecting needs `alasan` (`422`). Approving may change quantities (up to 3 decimals) and units by row position (0 drops a row; no or an empty `unit` keeps the requested one; the note gains "diubah head 5→3", or "diubah head 5 Kg→3 Pack" when the unit changed); nothing left = `422`. Decided already = `409 already_decided`. Approval → `{keputusan, created, merged, batchId}`. |
| POST | `/approvals/{id}/cancel` | ordering, purchasing | The requester withdraws a waiting request; otherwise `409`. |

Legacy `orders.php` answers the same through `GET ?action=accList`, POST `accPutus` / `accBatal`, and `batchOrder` with `accHead`.

## Stock Today

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/stock-today` | any | `{stock: {nama: {stock_now, stock_unit}}, as_of, count}` + version |
| PUT | `/stock-today` | ordering, purchasing | `{as_of, stock:{…}}` replaces the whole snapshot in one transaction. An empty map is refused (`422`, "stock kosong"). Version required. |

## Central Kitchen & Gudang Bar

Two warehouses, one ledger (the old backend's "dua gudang, satu mesin"). Every endpoint below takes **`gudang`**: `bar` = Gudang Bar, anything else (or nothing) = Central Kitchen — `?gudang=` on reads, in the body on writes. Central Kitchen goods are products with `sumber` `ck`/`both`; Gudang Bar goods have `sumber: bar`. Requests to a warehouse are order batches named `Central Kitchen` / `Gudang Bar`. A read by id finds a movement in either warehouse; an edit or delete from the other warehouse is refused (`422`, "mutasi ini milik …"). The warehouse is the `gudang` column of `ck_stock` (added by the old backend at runtime, DEFAULT `ck`). On a database without that column Central Kitchen works as before and every Gudang Bar call answers `422` "Gudang Bar belum aktif di database ini".

The balance is never stored: it is always SUM(masuk) − SUM(keluar) of the movements, and every quantity is stored in the item's base unit, converted once when written. Conversion understands `Pack` (× `packIsi`), the product's own `satuanDasar` + `isi` sizes (so `25 Botol` of a good stocked per `Dus` with `1 Dus = 50 Botol` stores `0.5`), and Kg↔Gram / Liter↔ML both ways. A unit that converts to nothing is refused (`422`) instead of stored wrong. Without a `satuanDasar` anything but `Pack` passes through, as the old backend did.

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/ck/balance?gudang=` | any | One row per product of the warehouse (`sumber` `ck`/`both`, or `bar`; `meta.gudang`), 0 when it has no movement yet: `{item, sumber, packIsi, packSatuan, kategori, satuanTampil, masuk, keluar, saldo, terakhir}`. Movements of items that are no longer CK products stay, flagged `hilang: true`. Not date-filtered (a balance is "now"). |
| GET | `/ck/movements?from=&to=&gudang=` | any | Newest first: `{id, gudang, tanggal, item, arah, qty (base unit), qtyInput, unitInput, sebab, status, ref, tim, pic, waktu, catatan, packIsi, packSatuan, diubahOleh, diubahAt, nUbah, batchId}` (`batchId`: the order batch of a check-in row, or the delivery batch sent with a delivery; pack size at the time; `diubah*` trace delivery edits, last one wins). `meta.versions` = `{id: version}`. |
| GET | `/ck/movements/{id}` | any | One movement + version. |
| POST | `/ck/movements` | purchasing | Manual movement `{item, arah: masuk\|keluar, qtyInput, unitInput?, sebab? (produksi\|terima\|penyesuaian\|rusak), tanggal?, tim?, catatan?, gudang?}`. The item must be a product of that warehouse. `pic` = the acting user. `201`. |
| PATCH | `/ck/movements/{id}` | purchasing | Same fields, any subset. Version required. A movement written by an order check-in (`ref` set) is refused (`422`, "mutasi dari pengajuan hanya berubah lewat check-in"). |
| DELETE | `/ck/movements/{id}` | purchasing | Version required. Check-in rows are refused (`422`). |
| POST | `/ck/deliveries` | ordering, purchasing | Outlet → warehouse `{item, qtyInput, unitInput?, tanggal?, tim?, catatan?, gudang?, batchId?}` (`batchId`: one "Catat Kiriman" submission, made by the app, `[A-Za-z0-9_-]` ≤ 40): a `masuk` row with `sebab: kiriman`, counted at once. Only goods also kept at the outlet (`diOutlet`). `201`. |
| PATCH | `/ck/deliveries/{id}` | ordering, purchasing | Change a delivery's `tanggal`, `qtyInput`, `unitInput`, `tim`, `catatan` (any subset; the item is fixed — a wrong item is corrected through a penyesuaian). The stock is recomputed with today's master, so typing back identical numbers still saves (a unit change after the delivery legitimately moves the stored qty). Only `sebab: kiriman` rows without a `ref`, and warehouse pick-ups (`sebab: pengajuan`, `arah: keluar`, with a `ref`) of Central Kitchen and Gudang Bar alike: a pick-up keeps its `pic` and its order (`ref`) takes the new `qty`/`unit`/`tglDatang`, so a later sync writes the same numbers back. The previous values join `data.diubah` (last 20: who + when); the row answers `diubahOleh`/`diubahAt`/`nUbah` for the "diubah \<nama\>" history line. Version required. |
| DELETE | `/ck/deliveries/{id}` | ordering, purchasing | Delete an Ordering history row: an outlet delivery (`sebab: kiriman`, no `ref`) or a warehouse pick-up (CK or Gudang Bar); a pick-up's order (`ref`) is deleted with it, otherwise the next sync would write the row back. Version required. Same page guard as PATCH. |

Order check-ins write and remove the `keluar` rows of Central Kitchen and Gudang Bar orders (each in its own warehouse) by themselves (`PATCH /orders/{nomor}` with `kedatangan`).

## Usage Panel records

Four kinds with the same endpoints: `usage` (event usage), `waste`, `handovers` (serah terima to Kitchen/Bar), `opname` (Daily SO). Modul `usage` for all of them.

| Method | Path | Notes |
|---|---|---|
| GET | `/{kind}?from=&to=` | Newest first (`tanggal`, then `waktu`). `meta.versions` = `{id: version}`. Lists never carry photos, only `adaFoto`. Optional paging (same contract as `/orders`): `page` + `per_page` (max 100, default 25) answer one page with `meta.total`/`page`/`per_page` (a page past the end is clamped to the last); paged lists also take `q` (any text of the record or its lines), `keluar=TIM` (`tim` = TIM) and `masuk=TIM` (`tujuan` = TIM, `tim` ≠ TIM). |
| GET | `/{kind}/{id}` | One record + version. |
| GET | `/waste/{id}/photo`, `/handovers/{id}/photo` | `{foto (data URL), fotoNama}`; `404` when there is none. |
| POST | `/{kind}` | `201`. `pic` = the acting user. |
| PATCH | `/{kind}/{id}` | Any subset of the fields; the rest keep their value. `foto` not sent keeps the photo, `""` removes it. Version required. |
| DELETE | `/{kind}/{id}` | Version required. |

Records (the old endpoints' shapes):

- **usage** `{id, tanggal, jenis, namaEvent, status: Rencana|Selesai, pic, tim, waktu, catatan, items:[{item, qty, unit, note}]}`. `tanggal`, `jenis` and one named line are required.
- **waste** `{id, tanggal, item, qty, unit, sebab, pic, tim, waktu, fotoNama, adaFoto, catatan}` (+ `foto` on write). `tanggal`, `item`, `qty > 0` are required.
- **handovers** `{id, tanggal, tujuan, penerima, pic, tim, waktu, fotoNama, adaFoto, catatan, items:[{item, qty, unit}]}`. `tanggal`, `tujuan`, a line with `qty > 0` and, for a new one, `foto` are required.
- **opname** `{id, tanggal, pic, tim, status: Draft|Selesai, waktu, catatan, items:[{item, unit, opening, masuk, sistem, fisik, note}]}`. Numbers not filled are `null` ("not counted" is not 0); `selisih` is never stored (always `fisik − sistem`).

**Team scoping.** When the switch is on (`STOCK_BATAS_PER_TIM`, default on only in `dev`), `usage`, `waste` and `handovers` show only the rows of the caller's teams (from the Office `keterangan`: Kitchen, Bar, Floor). Admins of `usage` see all; a user without a team sees nothing. The same lookup guards single reads, photos and writes (`404` outside the scope).

Nothing here changes the Stock Today snapshot (the next upload replaces it whole).

## Activity log

| Method | Path | Modul | Notes |
|---|---|---|---|
| POST | `/logs` | ordering, purchasing | `{entries:[{modul, aksi, tim?, ringkas?, data?}]}` → `{recorded}`. Entries without `modul`/`aksi` are skipped; `aktor` is the acting user; `waktu` is the server clock; `ringkas` is cut at 500 chars. Logging never fails the caller (an error answers `recorded: 0`). |
| GET | `/logs?from=&to=&modul=&q=&limit=` | purchasing **admin** | Newest first; `limit` default 300, max 2000; `q` searches `ringkas`, `aktor`, `aksi`, `tim`. With `page`/`per_page` (max 100, default 25) `limit` is ignored: one page + `meta.total`/`page`/`per_page` and `meta.modul` (every `modul` value in the log, for the filter). |

## HPP & Resep

Modul `hpp` for everything below (`/hpp/import`: HPP admins). Exception (G-25, #279): `GET /hpp/ingredients`, `/hpp/recipes`, `/hpp/settings` also open to `marketing` (read-only — Marketing's Menu Kalkulator reads the live recipe graph, as against the ungated legacy `hpp.php`); every write stays `hpp`. Records are the rows of the old `hpp.php` (snake_case columns). Costs are **not** computed by the server — the client computes them, cascading through recipes that use other recipes — except `per1` = `harga_beli / qty_beli` on each ingredient. `updated_by` is always the acting user. Versions are content hashes (the rename cascade into recipe lines does not bump `updated_at`).

| Method | Path | Notes |
|---|---|---|
| GET | `/hpp/resep-kru` | Modul `tree` or `hpp`. Active recipes only, for the crew: `{id, nama, jenis, tipe, seksi, yield_qty, yield_unit, catatan, bahan:[{nama, qty, satuan, ref} \| {catatan}]}` by `jenis, tipe, nama`, `meta.total`, `meta.jenis` (the kinds this caller may read). Kind follows the Office Tim column, whole word: `bar`/`barista` → `drink`, `kitchen`/`dapur` → `food`, both → both; `hpp` holders and Resep (`tree`) admins → both; any other Tim → `[]` and no rows. Built from a whitelist: no `harga_*`, `modal_manual`, cost or ingredient price ever. Since Dec 2026 `tree` no longer opens the priced reads below. |
| GET | `/hpp/bundle?products=1` | Single read for the HPP dashboard and Menu Kalkulator: `{ingredients, recipes, settings, products}` with the same data shapes as the individual reads. `products` is `null` unless requested and the caller holds a module that may read `/products`; `meta.settings_version` is the settings content hash. No per-row versions. |
| GET | `/hpp/ingredients` | `{nama, satuan, qty_beli, harga_beli, per1, vendor, produk, kategori, catatan, di_purchasing, dibeli_jadi, sisi_harga: ''\|beli\|resep, updated_at, updated_by}` by name. `meta.versions` = `{nama: version}`. Optional paging: `page` + `per_page` (max 100, default 25) answer one page + `meta.total`/`page`/`per_page`, filtered by `q` (nama, vendor, kategori) and `area=floor` (Barang Floor: paired with a Purchasing product whose `area` includes Floor, by name or `produk`) and `tanpa_harga=1` (no purchase price). A paged answer also carries `meta.ringkas` = `{semua, tanpa_harga, sisi_resep, tanpa_harga_cocok}` (whole list; the last one after `q`) and `meta.info` = `{nama: {dipakai, sisi, kategori, vendor, pasangan}}` for the page rows — recipes using it, the effective price side (stated, `dibeli_jadi` → `beli`, a same-name BASE recipe → `resep`), and category / main vendor of the Purchasing pair — so Bahan & Harga needs no full download. Without them every ingredient is returned (Kalkulator, recipes). |
| GET | `/hpp/ingredients/{nama}` | One + version. |
| POST | `/hpp/ingredients` | `201`. `di_purchasing` defaults to on: the name is then registered as a Purchasing product if missing (`meta.report.purchasingBaru`). `409 already_exists` when the name is taken (case-insensitive). |
| PATCH | `/hpp/ingredients/{nama}` | Only the fields sent change. `nama` different from the URL **renames**: every recipe line and the monthly usage follow (`meta.report.resepIkutBerubah`); `409` when the new name is taken. Version required. |
| DELETE | `/hpp/ingredients/{nama}` | Version required. Recipe lines naming it are left as they are (the screen warns first). |
| POST | `/hpp/ingredients-merge` | `{from, into}` + If-Match = the version of `from`: recipe lines and usage of `from` move to `into` (usage months that already hold `into` are dropped), then `from` is deleted; `into`'s price is untouched. → the `into` record, `meta.recipes`. |
| POST | `/hpp/ingredients-import` | `{rows:[…]}` upsert by name, never deletes, never renames. → `{baru, diubah, dilewati, galat:[names]}`. |
| POST | `/hpp/pull-products` | Every Purchasing product without an ingredient row gets a zero-priced one. → `{pulled}`. |
| POST | `/hpp/remove-shadows` | Deletes the ingredients named like a recipe, except when `sisi_harga` is set, a **base** recipe has that name, or a recipe uses it as an ingredient line. → `{deleted, names}` (first 50). |
| POST | `/hpp/align-names` | Renames every ingredient paired with a Purchasing product (`produk`) to that name (recipes follow) and clears the pairing; targets already taken are skipped. → `{renamed, cleared, conflicts}`. |
| GET | `/hpp/recipes` | `{id, nama, jenis: food\|drink, tipe: base\|dish, seksi, kode, yield_qty, yield_unit, harga_lama, harga_baru, harga_upsize, modal_manual, catatan, bahan:[{nama, qty, satuan, ref: bahan\|resep} \| {catatan}], aktif, di_purchasing, updated_at, updated_by}` by `jenis, tipe, nama`. | **Paged** (with `page`/`per_page`, Daftar Resep): filters `tab` (`dish`\|`base`\|`pras` — Prasmanan from `seksi`), `jenis`, `status` (`aktif`\|`nonaktif`), `q` (name, section); sort `urut` (`nama`\|`jenis`\|`seksi`\|`yield_qty`\|`bahan`\|`modal`\|`perunit`\|`harga_baru`\|`cogs`\|`aktif`) + `arah`, default name. Meta adds `ringkas {dish, base, pras}` (every recipe), `jumlah {jenis:{semua,food,drink}, status:{semua,aktif,nonaktif}}` and `hitung[id] {modal, perunit, cogs, bahan}` — the one place the SERVER costs recipes (`StockHppCosting`, a port of the client's `utils/stock-hpp.ts`; keep both in step).
| GET | `/hpp/recipes/{id}` | One + version. |
| POST | `/hpp/recipes` | `201`. The server makes the `id` unless one is sent (`409` when taken). `kode` is upper-cased; a zero `yield_qty` becomes 1. `di_purchasing` registers the recipe as a Central Kitchen product (`sumber: ck`) if missing. |
| PATCH | `/hpp/recipes/{id}` | Only the fields sent change; `bahan` is replaced whole when sent. Version required. |
| DELETE | `/hpp/recipes/{id}` | Version required. |
| PUT | `/hpp/recipes/{id}/dibeli` | Body `{dibeli: bool, vendor?: string ≤ 120}` (Dec 2026): a Prasmanan recipe (`seksi` starts with PRASMANAN, else `422`) bought from a vendor instead of cooked. Stored in settings as `prasmananDibeli` (recipe ids), not as a column (`hpp_resep` is legacy). No version needed: one id flips under the settings row lock. `vendor` (HPP's vendor for the menu, the default vendor in Monitor Order › Event) goes to `prasmananVendor` `{recipe id: vendor}`: omitted = unchanged, `''` = cleared, `dibeli: false` clears it. Returns `{id, dibeli, vendor, prasmananDibeli, prasmananVendor}`. Monitor Order › Event (`/event-snacks`) lists them from the coming events. |
| POST | `/hpp/recipes-import` | `{rows:[…]}` upsert by id, deletes no recipe (the lines of an uploaded recipe are replaced). → `{baru, diubah, lewat, galat}`. |
| GET | `/hpp/usage/{YYYY-MM}` | `{bulan, baris:[{bahan, sa, beli, resep, spoil, team, rnd, comp, opname, …}], penjualan, catatan, daftarBulan}` + version (other months do not change it). |
| PATCH | `/hpp/usage/{YYYY-MM}` | `{baris?, penjualan?, catatan?}`: rows are upserted by `bahan` (rows not sent are kept), the sales figure and note are kept unless sent. Version required. |
| GET / PATCH | `/hpp/settings` | `{targetFood, targetDrink, buffer, lampuKuning, lampuMerah}` (defaults 0.33, 0.33, 0.05, 3, 8); only these keys, as numbers. Version required on PATCH. Once a menu was marked, the read also carries `prasmananDibeli` (list of recipe ids) and, once a vendor was set, `prasmananVendor` (`{recipe id: vendor}`), see `/hpp/recipes/{id}/dibeli`; PATCH ignores both. |
| POST | `/hpp/import` | `{bahan:[…], resep:[…], replace?}` — the one-time move from Excel. `409 hpp_not_empty` when HPP already holds data, unless `replace` (which wipes both tables first). All-or-nothing: a bad row (`422`) rolls the whole import back. |

Numbers are read like the old screen sends them: everything but digits, `.` and `-` is dropped (`"Rp 25.000"` → 25.0 — dots are decimals).

## Crew, settings & training

`users` is the Purchasing crew, `ordering_users` the Ordering kitchen crew: two tables, one contract.

| Method | Path | Modul | Notes |
|---|---|---|---|
| GET | `/users`, `/ordering-users` | purchasing / ordering **admin** | All, by name. `{id, name, role, keterangan}` — **the PIN is never returned**, only written. `meta.versions` = `{id: version}`; a row's version is a hash of its stored `data` JSON. |
| GET | `/users/{id}`, `/ordering-users/{id}` | ″ | One + version. |
| POST | `/users`, `/ordering-users` | ″ | `{id?, name, pin?, role?, keterangan?}` → `201`. The server makes an `id` (`u-<12 hex>`) when one is not sent. `role` default `full`. `409 already_exists` when the id is taken. |
| PATCH | `/users/{id}`, `/ordering-users/{id}` | ″ | Only the fields sent change; a `pin` that is not sent keeps the old one (the old endpoints blank it). `422` when the body's `id` differs from the URL. Version required. |
| DELETE | `/users/{id}`, `/ordering-users/{id}` | ″ | Version required. The last `admin` of `users` cannot be deleted → `409 last_admin` (the old `users.php` refuses it too; `ordering_users` has no such guard). |
| POST | `/ordering-users-import` | ordering admin | `{users:[{id?, name, pin?, role?, keterangan?}]}` upsert by id in one transaction, deletes nobody. → `{seeded}`. |
| GET | `/settings/{ordering\|purchasing}` | ″ | `ordering` = `{perms}`; `purchasing` = `{perms, templates}`. `meta.available` is `false` while the `stock_settings` table is missing and `meta.version` is then the hash of the empty default. |
| PUT | `/settings/{ordering\|purchasing}` | ″ | Only the keys sent change. Version required, then `503 settings_unavailable` while the table is missing — the settings are never silently invented. |
| GET | `/training` | ordering admin | `{usage: {files, last_date, next_from}, sales_detail: {…}}` — the two archive folders, newest file's date. |
| POST | `/training` | ″ | `{target: usage\|sales_detail, fileName, contentB64}` → `201` `{name, size, target}`. `.xlsx`/`.xls` only, ≤ 12 MB, and the magic bytes are checked. The stored name is `Ymd-His_<sanitised stem>.<ext>` — the browser's name is never used as a path. |
| GET | `/training/{target}` | ″ | `{name, size, mtime}` list, `meta.total`. |
| GET | `/training/{target}/{name}` | ″ | The file itself, as an attachment. |

**`stock_settings` does not exist** in the restored production and dev dumps. The old endpoints answer `500 kesalahan server` there and stay that way (they are frozen); v1 says so honestly instead of failing — reads return the empty default with `meta.available: false`, writes refuse with `503 settings_unavailable`. Create the table deliberately during a cutover; no migration here does it.

**Training is a file store**, not a spreadsheet service: the Panel POSTs a raw POS `.xlsx`/`.xls` export as base64, the server stores it and answers the archive status. Nothing parses the workbook; the forecast model is a separate process. The old `training.php` keeps its own rules — `list`/`get` need `API_TOKEN` (`403` when it is empty, "unduh arsip butuh API_TOKEN diatur di config.php") and it accepts any base64 with the right extension, while v1 also checks the size and the magic bytes.

## My role — `GET /me`

Any stock Modul. The caller's own role inside Ordering and Purchasing (only the Modul it holds) and what each screen allows: `{ordering?: {role, perms}, purchasing?: {role, perms}}`, `perms` = `{page: 0|1|2}` (Tak terlihat / Lihat / Boleh ubah). Role as the old Panels resolved it: Modul admin = `admin` (everything 2); else the crew list row matched by Office id, then by name (case-insensitive); not listed = `full`. Ordering roles `full` / `checkin`, pages `order, ck, gb, checkin, restock, forecast` (defaults: `checkin` sees no `order`/`ck`, only views `gb`). Purchasing roles `full` / `view`, pages `dashboard, jemput, ck, overview, database, users`. The saved Akses Halaman matrix overrides the defaults when `stock_settings` exists.

**Server guard (v1 only):** for a caller holding Ordering but not Purchasing, `POST /orders/batches` (page `order`, `ck` for a "Central Kitchen" batch, `gb` for "Gudang Bar"), `POST /ck/deliveries`, `PATCH` and `DELETE /ck/deliveries/{id}` (page `ck` / `gb` by warehouse) need 2 on that page, else `403 forbidden`. Likewise for a Purchasing role that may only view (`view`), unless the caller is a Purchasing admin or holds the other Panel named here: product writes (`database`; HPP holders pass), vendor writes and imports (`database`), `orders/archive` / `unarchive` (`dashboard`), CK manual movements (`ck`), `PATCH /orders/{nomor}` (`dashboard` or `jemput`; Ordering holders pass) and `DELETE /orders/{nomor}` (`dashboard`; Ordering holders pass). Legacy endpoints keep the old browser-only guard.

## Errors

| Status | `error.code` | When |
|---|---|---|
| 401 | `unauthenticated` | No or bad token |
| 403 | `module_not_granted` | None of the required Modul |
| 403 | `forbidden` | The caller's Ordering role may not edit that screen (below) |
| 404 | `not_found` | Unknown name / order number |
| 409 | `already_exists` / `batch_not_found` / `hpp_not_empty` / `last_admin` / `version_conflict` | See above |
| 422 | `validation_failed` | Bad body; legacy reasons are passed through (`nama produk kosong`, `newQty bukan angka`, `format tanggal jemput harus YYYY-MM-DD`, `stock kosong`, `tanggal wajib diisi`, `foto bukti wajib diunggah`, `barang bukan barang Central Kitchen: …`, `Hanya berkas .xlsx/.xls.`, `Isi berkas tidak terbaca.`, …) |
| 428 | `version_required` | Write without a version |
| 503 | `settings_unavailable` | Writing Akses Halaman while `stock_settings` is missing |

## Break & Loss — `/stock/breakloss` (module `breakloss`)

Legacy `stock-mysql/breakloss.php` + `lib_stock_breakloss.php` (9–10 Oct 2026), panel `deploy/stock/breakloss`.
**Inventory** (plates, glasses, bar tools) that breaks or goes missing — not ingredients (that is Waste).
Its own Office key `breakloss`; the superadmin grants it in Kelola Akses.

Tables `bl_item` / `bl_mutasi` live in the stock database and are created by the legacy PHP at runtime
(`bl_pastikan`). The API never runs DDL: until they exist every endpoint answers **503 `breakloss_unavailable`**
(editing a movement also needs the later `riwayat` / `diubah_*` columns). Not available when stock runs on `core`.

| Method | Path | Notes |
|---|---|---|
| GET | `/stock/breakloss?dari=&ke=` | `{items, mutasi}`. `items[]`: `id, nama, kategori, satuan, lokasi, harga, stokMin, aktif, catatan, thumb, adaFoto, stok, nMutasi, totBreak, totLoss, dibuatOleh, dibuatAt, diubahOleh, diubahAt` — `stok` = SUM of every live movement (whole history, never the range); `totBreak`/`totLoss` all time, positive. `mutasi[]` (only the range filters these; newest first, max 3000): `id, itemId, tanggal, jenis, qty (signed), harga, sebab, pic, tim, catatan, adaFoto, oleh, waktu, batalAt, batalOleh, batalAlasan, diubahOleh, diubahAt, riwayat[]`. Lists carry `thumb`, never the full photo. |
| GET | `/stock/breakloss/items/{id}/photo` · `/movements/{id}/photo` | `{foto, fotoNama}` (data URI); 404 when there is none |
| POST | `/stock/breakloss/items` | `{nama, kategori?, satuan? (default "pcs"), lokasi?, harga?, stokMin?, catatan?, stokAwal?, foto?, thumb?, fotoNama?}` → 201 `{id}`. The opening stock is recorded as a `masuk` movement (sebab "Stok awal") in the same transaction. Name unique → 422 `Nama barang "…" sudah terdaftar.` |
| PATCH | `/stock/breakloss/items/{id}` | Same fields minus `stokAwal`. `foto`/`thumb` **absent or null = keep**, `""` = remove. → `{id}` |
| PUT | `/stock/breakloss/items/{id}/active` | `{aktif: bool}` — deactivate/reactivate, never delete. → `{id, aktif}` |
| POST | `/stock/breakloss/movements` | `{itemId, jenis: break\|loss\|masuk\|opname, tanggal, qty (break/loss/masuk) \| fisik (opname), sebab (required for break/loss), tim?, catatan?, foto?, fotoNama?}` → 201 `{id, delta, stok, mutasi}`. Opname: the server computes `fisik − stok` with the item row locked. The item price is copied onto the row. A deactivated item is refused. |
| PATCH | `/stock/breakloss/movements/{id}` | **Live break/loss rows only** (masuk/opname: cancel and record again). `{itemId, jenis: break\|loss, tanggal, qty, sebab, tim?, catatan?, foto?, fotoNama?}`. The previous values are appended to `riwayat` (last 20) with `diubahOleh/At`. Same item keeps the row price; another item takes its price; moving to a deactivated item is refused. Photo absent = kept. → `{id, stok, mutasi}` |
| POST | `/stock/breakloss/movements/{id}/cancel` | `{alasan}` (required). Once only: a cancelled row → 404 `catatan tidak ditemukan atau sudah dibatalkan`. → `{id, mutasi}` |

Rules: every quantity is a whole number (`qty`, `fisik`, `stokAwal`, `stokMin`); `harga`/`stokMin` not negative;
photos must be `data:image/(jpeg|png|webp|gif);base64,…` (≤ 4 MB, thumbnail ≤ 300 KB). `pic` and `oleh` are the
acting user. Validation errors are 422 `validation_failed` with the legacy message; missing fields also come as
`details.kurang` (e.g. `["sebab","qty"]`). There is **no DELETE** route.
