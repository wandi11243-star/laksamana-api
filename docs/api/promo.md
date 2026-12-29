# Promo & Voucher API (`/api/v1/promo`)

The Office module Promo & Voucher: programs (regular, birthday, special day,
voucher, sponsor, partner, loyalty), approval, unique voucher codes, the
cashier's counter, partners, reports and the guest view. Greenfield on `core`;
no legacy backend.

Errors use the v1 envelope with Indonesian messages meant for the screen.

## Access

`auth:sanctum` + `module:promo`. Inside, each person has one role and some
divisions (table `promo_anggota`, set on the module's Pengaturan screen). A
module admin of `promo` (or superadmin) is always `manajemen`; a holder nobody
set up is `kru` with no division.

| Right | Roles |
|---|---|
| create and change programs, partners | manajemen, marketing |
| approve | manajemen |
| check a code | manajemen, marketing, spv, kasir, host |
| record a use | manajemen, spv, kasir |
| cancel a use | manajemen, spv, finance |
| reports | manajemen, marketing, spv, finance |
| hand out vouchers | manajemen, marketing, host |
| see costs (`hpp`, discount totals) | manajemen, marketing, finance |
| see history and who has read | manajemen, marketing, spv |
| settings, team, special days | manajemen |

Crew outside manajemen, marketing, spv and finance see only published programs
of their divisions. The counter roles also get every published program
(`lihat: false`), because a guest may show any of them.

Register and grant the module key to a first user with
`php artisan office:grant <login> promo`.

## The program shape

```json
{ "jenis": "promo", "nama": "…", "ringkas": "…",
  "manfaat": { "t": "persen|potong|gratis|bxgy|paket|poin", "n": 20, "max": 30000, "item": "", "beli": 1, "dapat": 1, "qty": 1, "normal": null },
  "syarat": { "min": 50000, "hari": [1,2,3], "jam": ["10:00","15:00"], "kanal": ["dine"], "kecuali": [], "ultah": null, "bukti": "", "gabung": false, "catatan": "" },
  "mulai": "2027-01-01", "selesai": "2027-01-31",
  "kuota": { "total": 100, "hari": null, "orang": 1 },
  "kodeMode": "tanpa|umum|unik", "kodeUmum": "", "awalan": "",
  "mitra": "", "event": { "nama": "", "tgl": "", "lokasi": "" },
  "balik": [ { "t": "Logo di backdrop", "ok": false } ],
  "hpp": null, "div": ["kasir"], "instr": {}, "publik": true, "pic": "" }
```

Reads add `id, kode (PRM-001), status, versi (content version the team reads),
version (write version), ubah, oleh, dibuat, setuju, tolak, revisi, lihat,
hitung {n,hariIni,potong,hpp,omzet,orang}, voucher {siap,bagi,pakai,batal}`.
Times are WIB `YYYY-MM-DDTHH:MM`; the operating day ends at 04.00.

## Endpoints

| Method | Path | Body / notes |
|---|---|---|
| GET | `state` | `saya, hariOps, set, program[], mitra[], hari[], anggota[], baca{}, pakaiHariIni[], nilaiBulanIni` |
| GET | `program/{id}` | `voucher[], pakai[], riwayat[]` (each by role) |
| POST | `program` | `{program, draft}` → `201 {id, hasil}`; `hasil` = `draft`, `ajukan`, `terbit` |
| PUT | `program/{id}` | `If-Match`. Published program: `hasil` = `diubah`, or `revisi` when it needs approval (old version keeps running) |
| DELETE | `program/{id}` | `If-Match`, drafts only |
| POST | `program/{id}/status` | `{aksi: jeda|lanjut|stop}` |
| POST | `program/{id}/setuju` | `If-Match`. Approves a submitted program or a waiting revision |
| POST | `program/{id}/kembalikan` | `If-Match`, `{alasan}` |
| POST | `program/{id}/baca` | "I have read it" |
| PATCH | `program/{id}/imbalan/{imbalan}` | `{ok}` |
| POST | `program/{id}/voucher/bagikan` | `{jumlah, nama}` |
| PATCH | `voucher/{id}` | `{aksi: bagi|batal, nama}`; a cancelled code is replaced |
| POST | `cek` | `{program?, kode?, sub, hargaItem, hp, lahir, kanal, bukti, bill}` → `{program, voucher, ok, tolak[], kurang[], cek[], potong, hpp, bayar}` |
| POST | `pemakaian` | as `cek` plus `nama`; decided again under a lock → `201 {id, potong, bayar, sisa, program}`; `422 rejected` with `details.tolak` |
| POST | `pemakaian/{id}/batal` | `{alasan}` |
| GET | `pemakaian?dari&sampai` | rows for reports |
| GET | `tamu` | public running and coming programs, no costs or crew text |
| GET | `klien?hp=` | the Database Klien record (`nama, perusahaan, lahir`) or `null` |
| GET | `riwayat-klien?hp=` | last 20 uses of this number; holders of the `marketing` module, or a promo role that may `cek` or `laporan` |
| PUT | `pengaturan` | `{batasPersen, batasBiaya, sponsorSetuju, ingatHari, ingatKuota, rataBill}` |
| GET | `akun` | active Office accounts to add to the team |
| PUT/DELETE | `anggota/{userKey}` | `{peran, div[], jabatan}` |
| POST, PUT | `mitra`, `mitra/{id}` | `{nama, tipe, pic, hp, catatan}`. `state` leaves `pic`, `hp` and `catatan` empty for host and kru |
| POST | `hari` | `{nama, tanggal, tahunan}` |

## Rules worth knowing

- Approval is needed when the discount reaches `batasPersen`, the cost with a
  full quota is above `batasBiaya` or cannot be computed, or it is a sponsor
  program (`sponsorSetuju`).
- One program per bill per day (unique-code programs may repeat: each voucher is
  its own use). Two programs share a bill only when both set `gabung`.
- Phone numbers are stored as `62…`; the per-guest limit and the link to
  Database Klien compare them that way. Voucher users are **not** added to
  Database Klien.
- Recording and cancelling share one lock; a single-use voucher cannot be spent
  twice.

## Deviation from ADR-0007

People are stored as the Office user key (`*_user`) without a foreign key to
`user`: identity is not on `core` in every environment, and a use record must
always say who did it. The operating day uses the 04.00 cut-off directly; it is
not yet tied to a Lokasi's Hari Operasional.

Once vouchers have been handed out a program cannot leave `kodeMode: unik` (422 on `kodeMode`,
also when approving a revision). A voucher code is refused when its program no longer uses unique codes.

`syarat.member: true` limits a program to reservation members: `cek` and `pemakaian` need the guest's `hp`,
and a number that is not in the Reservasi member register is refused.

