# Pembayaran — Mandiri SNAP QRIS

Dynamic QRIS from Bank Mandiri for reservation DPs, over SNAP (ASPI
"Standar Nasional Open API Pembayaran"). Xendit stays the live provider until
the owner sets `PAYMENT_PROVIDER=mandiri`; nothing here runs while
`SNAP_MANDIRI_ENABLED` is false.

## Flow

```
n8n bot ──POST /api/v1/pembayaran/qris──► API ──(token RSA + HMAC)──► Mandiri: QR generate
guest scans & pays
Mandiri ──POST /snap/v1.0/qr/qr-mpm-notify──► API: verify X-SIGNATURE, de-dup, answer 2005200
                                              └─► n8n "Mandiri Lunas" webhook (SNAP_MANDIRI_FORWARD_URL)
                                                  marks the DP paid, WA lunas, kwitansi
```

## Endpoints

| Method | Path | Gate | Purpose |
|---|---|---|---|
| GET | `/api/v1/pembayaran/provider` | automation token | `{provider, mandiriReady}` — which provider the bots use |
| POST | `/api/v1/pembayaran/qris` | automation token | body `{partnerReferenceNo, amount, validityMinutes?}` → `{partnerReferenceNo, referenceNo, qrContent, qrUrl, expiresAt}`; 503 `mandiri_not_ready` until configured |
| GET | `/api/v1/pembayaran/qris/{partnerReferenceNo}?referenceNo=` | automation token | status from Mandiri (`paid` when `latestTransactionStatus` = `00`) |
| POST | `/snap/v1.0/qr/qr-mpm-notify` | SNAP X-SIGNATURE | **Callback URL given to Mandiri** (SNAP service 52) |

`partnerReferenceNo` is the reservation id (e.g. `wa-459-20261205-1930-p4`).

### Callback answers (SNAP envelope `{responseCode, responseMessage}`)

| HTTP | responseCode | When |
|---|---|---|
| 200 | `2005200` | accepted (also for a repeat of the same payment+status) |
| 400 | `4005202` | missing X-TIMESTAMP / X-SIGNATURE / mandatory body field |
| 401 | `4015200` | bad signature or timestamp outside ±10 min |
| 500 | `5005201` | hand-off to n8n failed — Mandiri retries |
| 503 | `5035201` | Mandiri integration disabled |

### Hand-off payload to n8n (header `X-Laksamana-Token`)

```json
{"provider":"mandiri","paid":true,"status":"00","statusDesc":"Success",
 "referenceNo":"…","partnerReferenceNo":"wa-…","amount":200000,"currency":"IDR",
 "payer":"…","paidAt":"…"}
```

## Configuration (`config/snap.php`, `.env`)

```
PAYMENT_PROVIDER=xendit                # xendit | mandiri
SNAP_MANDIRI_ENABLED=false
SNAP_MANDIRI_BASE_URL=                 # sandbox / production host from Mandiri
SNAP_MANDIRI_CLIENT_ID=                # X-CLIENT-KEY
SNAP_MANDIRI_CLIENT_SECRET=
SNAP_MANDIRI_PARTNER_ID=
SNAP_MANDIRI_CHANNEL_ID=
SNAP_MANDIRI_MERCHANT_ID=
SNAP_MANDIRI_TERMINAL_ID=
SNAP_MANDIRI_STORE_ID=
SNAP_MANDIRI_PRIVATE_KEY_PATH=         # our RSA-2048 PEM, outside the web root
SNAP_MANDIRI_BANK_PUBLIC_KEY_PATH=     # Mandiri's public key PEM
SNAP_MANDIRI_NOTIFY_SIGNATURE=asymmetric   # or symmetric (HMAC with client secret)
SNAP_MANDIRI_FORWARD_URL=              # n8n webhook, e.g. https://n8n.laksamanamuda.id/webhook/mandiri-lunas
SNAP_MANDIRI_FORWARD_TOKEN=
```

Paths default to the SNAP ones (`/v1.0/access-token/b2b`, `/v1.0/qr/qr-mpm-generate`,
`/v1.0/qr/qr-mpm-query`); override with `SNAP_MANDIRI_PATH_*` if Mandiri prefixes them.

## Open points (confirm with Mandiri)

- How the notification is signed (asymmetric with Mandiri's key, or HMAC) — both supported.
- Whether Mandiri first requests an access token from us before notifying (inbound
  `/v1.0/access-token/b2b`); not built yet.
- Exact `additionalInfo` fields for QR generate and the paid-time field in the notification.
