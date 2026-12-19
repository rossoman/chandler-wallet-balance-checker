<div align="center">

# 🔎 Chandler

### Fast Bitcoin & Ethereum wallet balance checker — self-hosted API, bulk file checks, client cabinet

**English** · [Русский](README.ru.md)

[![Release](https://img.shields.io/github/v/release/rossoman/chandler-wallet-balance-checker?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/rossoman/chandler-wallet-balance-checker/total?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/releases)
[![License: MIT](https://img.shields.io/github/license/rossoman/chandler-wallet-balance-checker?style=flat-square)](LICENSE)
[![Stars](https://img.shields.io/github/stars/rossoman/chandler-wallet-balance-checker?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/stargazers)
<br>
![Go](https://img.shields.io/badge/Go-API-00ADD8?style=flat-square&logo=go)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel)
![Filament](https://img.shields.io/badge/Filament-5-FDAE4B?style=flat-square)
![Networks](https://img.shields.io/badge/Bitcoin%20%7C%20Ethereum-lightgrey?style=flat-square)

[**⬇️ Download**](https://github.com/rossoman/chandler-wallet-balance-checker/releases/latest) ·
[**🚀 Quick start**](#start) ·
[**🔌 API**](#api) ·
[**❓ FAQ**](#faq) ·
[**💖 Donate**](#donate)

</div>

---

You have a list of addresses — a hundred or a hundred million — and want to know **which of them hold coins**.
Chandler loads a balance dump of every funded Bitcoin and Ethereum address into memory and answers
from there: no node, no third-party API, no rate limits you did not set yourself.

| | |
|---|---|
| ⚡ **Fast** | Go API over an in-memory index: ~100,000+ requests per second on one server, 100 million addresses from a file in about 30 seconds |
| 🪙 **Bitcoin + Ethereum** | Legacy `1…`, P2SH `3…`, SegWit `bc1q…`, Taproot `bc1p…`, ETH `0x…` — the network is detected from the address |
| ✅ **Real validation** | base58check, bech32 / bech32m (BIP-173/350), EIP-55 checksum — a typo is `valid: false`, not "balance 0" |
| 📦 **Bulk checks** | batch requests, fire-and-forget lists of any size, resumable file uploads up to 20 GB; the result contains only addresses with a balance |
| 🧮 **Exact numbers** | satoshi and wei as integers, no floats anywhere |
| 🔑 **API keys** | free tier with a per-IP limit, unlimited paid keys with an expiry date, usage statistics |
| 👤 **Client cabinet** | invite links with a trial period, batch checks in the browser, "your wallets", CSV export |
| 📣 **Telegram** | a bot reports finished checks and sends the found addresses as a file |
| 🛠️ **Admin panel** | Filament: keys, clients, check jobs, lookup log, totals |
| 🌍 **English & Russian** | site, client dashboard, docs, admin panel and bot messages; the language follows the browser, a switcher or `APP_LOCALE` |
| 🔄 **Zero-downtime updates** | build a new index from a fresh dump — the running server swaps it in |

## 🧱 How it works

```
            ┌────────────── nginx ──────────────┐
 /api/ ───▶ │  Go API  (cmd/checker)            │  in-memory index of all funded addresses
            │  check · batch · batches · jobs   │  ← storage/app/data/<network>.idx
            ├───────────────────────────────────┤
 the rest ─▶│  Laravel Octane + Filament        │  site, client cabinet, admin panel, docs
            └───────────────────────────────────┘
                     MySQL: keys, usage, jobs, found wallets          Redis: cache, one-time codes
```

- The address base lives **only in Go**: `checker build` turns a dump into a compact hash-table file
  (`<network>.idx`, CRC32C-protected), and the server maps it into memory. MySQL never stores the base.
- Memory: about 2.6 GB for Bitcoin and 8.2 GB for Ethereum, twice that for a moment while an index is being swapped.
- Until a network's index is loaded the API answers `503`, never "balance 0".

<a id="start"></a>

## 🚀 Quick start

Requirements: PHP 8.3+, Composer, Go 1.27+, MySQL 8, Redis.

```bash
git clone https://github.com/rossoman/chandler-wallet-balance-checker.git
cd chandler-wallet-balance-checker

composer install
cp .env.example .env && php artisan key:generate
# in .env: DB_CONNECTION=mysql and DB_*, ADMIN_EMAIL / ADMIN_PASSWORD,
#          CHECKER_GO_BIN=/absolute/path/to/go/bin/checker
#          optional: APP_LOCALE=en|ru (default language), CHECKER_DISPLAY_TZ=UTC (time zone shown to people)
php artisan migrate
php artisan db:seed                      # creates the admin user

(cd go && go build -o bin/checker ./cmd/checker)   # or take a prebuilt binary from Releases

# load the bundled sample base (a few well-known rich addresses)
php artisan wallets:import database/sample-wallets.tsv

go/bin/checker -env .env -listen 127.0.0.1:8096 &   # API
php artisan serve                                    # site and admin panel
```

- Site: `http://127.0.0.1:8000/`, admin panel: `/admin`, client docs: `/docs`
- API: `curl http://127.0.0.1:8096/api/v1/check/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo`

## 🗄️ Loading the address base

```bash
php artisan wallets:import bitcoin.tsv.gz --as-of=2026-11-03T20:58:29Z
php artisan wallets:import ethereum.tsv.gz --network=ethereum --as-of=2026-11-03T19:59:23Z
```

- Format: `address<TAB>balance`, one per line, plain TSV or `.gz`. Bitcoin balances in satoshi,
  Ethereum in wei (address with or without `0x`). [Blockchair dumps](https://blockchair.com/dumps) come in exactly this shape.
- `--as-of` is the date the balances are valid for; it is returned in every answer.
- The build prints a reconciliation right away: lines in the dump, addresses, total sum.
- The running server notices the new file and swaps the index without downtime.

The command is a wrapper around `checker build -network … -in … -data storage/app/data`.

<a id="api"></a>

## 🔌 API

```
GET  /api/v1/check/{address}
POST /api/v1/check            {"address": "..."}
POST /api/v1/check/batch      {"addresses": ["...", "..."]}

# fire-and-forget list of any size (key required): JSON, plain text or .gz
POST /api/v1/batches?name=...        → 202 {"id", "status_url", "result_url"}
#   or {"groups": [{"id", "comment", "addresses": [...]}]} — found addresses keep their group_id and comment

# file check with resumable upload (key required)
POST /api/v1/jobs                    {"filename": "...", "size": <bytes>}
PUT  /api/v1/jobs/{id}/chunk?offset=N    a part of the file, up to 8 MB; 409 → {"uploaded": N}
GET  /api/v1/jobs/{id}               status and totals, result_url when done
GET  /api/v1/jobs/{id}/result        found.csv.gz — only addresses with a balance
GET  /api/v1/jobs/{id}/groups        totals per group
GET  /api/v1/jobs                    the last 50 jobs
```

Answer:

```json
{
  "address": "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo",
  "valid": true,
  "network": "bitcoin",
  "type": "p2sh",
  "found": true,
  "balance": 24859759262947,
  "balance_btc": "248597.59262947",
  "as_of": "2026-11-03T20:58:29+00:00"
}
```

- `valid` — the address is well-formed and its checksum matches.
- `found` — the address is in the base. A valid address that is not there is returned with balance `0`.
- Ethereum `balance` is a **string** in wei: values above 2^53 cannot be passed as a JSON number safely.

| | Limit | Addresses per batch |
|---|---|---|
| No key | `CHECKER_API_RATE_LIMIT` requests per minute per IP (120); `0` — key only | `CHECKER_BATCH_MAX` (100) |
| With a key | unlimited | `CHECKER_BATCH_MAX_KEY` (1000) |

The key goes in `X-API-Key: wc_…` or `Authorization: Bearer wc_…`. Keys are issued in the admin panel,
shown once and stored as sha256 only.

Ready-made clients for file checks — upload in parts, resume, wait, download the result:
[`check-file.py`](public/clients/check-file.py) (Python 3, no packages) and
[`check-file.sh`](public/clients/check-file.sh) (bash + curl).

```bash
export WC_API=https://your-host/api/v1
export WC_API_KEY=wc_...
python3 check-file.py addresses.txt
```

## 📣 Telegram notifications

Set `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET` (any random string) and optionally `TELEGRAM_BOT_USERNAME`
in `.env`, run `php artisan telegram:webhook` and restart the Go service. Clients subscribe a chat or a group
from the cabinet; the bot writes right after a check finishes and attaches the found addresses as a `.txt` file.

## 🚢 Production

- **Octane**: `php artisan octane:install --server=roadrunner`, then
  `php artisan octane:start --server=roadrunner --port=8095 --workers=auto --max-requests=10000`.
- **nginx**: `/api/` goes to the Go API, `/api/v1/jobs` and everything else to Octane; result files are served
  by nginx itself via `X-Accel-Redirect`. See [`deploy/nginx/crypto.conf`](deploy/nginx/crypto.conf).
- **systemd**: [`deploy/systemd/`](deploy/systemd) — units for the Go API and Octane, with OOM and memory limits.
- **Deploy script**: [`bin/deploy`](bin/deploy) — tests → upload of the committed `HEAD` → migrations → atomic switch →
  health check with automatic rollback. Configure it with `DEPLOY_*` variables:

```bash
DEPLOY_HOST=example.com bin/deploy
DEPLOY_HOST=example.com bin/deploy rollback
```

## 🧪 Tests

```bash
php artisan test              # needs a MySQL database crypto_test, see phpunit.xml
cd go && go test ./...
```

<a id="faq"></a>

## ❓ FAQ

<details>
<summary><b>Where do I get the balances?</b></summary>

From any dump in the `address<TAB>balance` format — for example the daily Blockchair dumps of Bitcoin and
Ethereum addresses, or your own export from a node. Chandler does not download anything by itself.
</details>

<details>
<summary><b>How fresh are the balances?</b></summary>

As fresh as your dump. Every answer carries `as_of` — the date the base is valid for. Load a new dump
whenever you like; the server swaps the index without a restart.
</details>

<details>
<summary><b>Does it show tokens or transaction history?</b></summary>

No — only the native balance (BTC, ETH) of an address at the dump date. That is what makes it this fast.
</details>

<details>
<summary><b>How much memory does it need?</b></summary>

About 11 GB for both full indexes, around 24 GB under load, plus the size of one index while it is being
swapped. The sample base runs on a laptop.
</details>

<details>
<summary><b>Are the checked addresses stored?</b></summary>

Uploaded lists are deleted right after the check. Results are kept for 7 days; jobs that found nothing are
removed after a day. Only addresses with a balance get into "your wallets".
</details>

## 📚 Links

- Address formats: [BIP-173 (bech32)](https://github.com/bitcoin/bips/blob/master/bip-0173.mediawiki) ·
  [BIP-350 (bech32m)](https://github.com/bitcoin/bips/blob/master/bip-0350.mediawiki) ·
  [EIP-55](https://eips.ethereum.org/EIPS/eip-55)
- Sister project: [Monica](https://github.com/rossoman/monica-bip39-recovery) — BIP39 seed phrase recovery
- Found a bug or have an idea? [Open an issue](https://github.com/rossoman/chandler-wallet-balance-checker/issues)

<a id="donate"></a>

## 💖 Donate

<div align="center">

**Chandler saved you time or money? A small tip keeps the project alive.** 🙏

<table>
  <tr>
    <th>₿ Bitcoin</th>
    <th>Ξ Ethereum & EVM</th>
    <th>₮ USDT · Tron</th>
  </tr>
  <tr>
    <td align="center"><img src=".github/assets/qr-btc.svg" width="160" alt="Bitcoin QR"></td>
    <td align="center"><img src=".github/assets/qr-evm.svg" width="160" alt="Ethereum QR"></td>
    <td align="center"><img src=".github/assets/qr-tron.svg" width="160" alt="Tron QR"></td>
  </tr>
  <tr>
    <td align="center"><sub>BTC</sub></td>
    <td align="center"><sub>ETH · USDT · USDC<br>ERC-20 · BEP-20 · Polygon · Arbitrum · Base</sub></td>
    <td align="center"><sub>USDT TRC-20 · TRX</sub></td>
  </tr>
</table>

</div>

```text
BTC          bc1qvlc3kjnrg760qzgsjqxzn23gerrararlq0gtxr
ETH / EVM    0x52ef63516b3a899b1de9ff2d8a01471fbbaf5fc7
USDT TRC-20  TM7LEeLqwnxTh6JjAsSq9Vud16Zbh2geXH
```

> [!WARNING]
> Check the network before sending: **TRC-20 only to the `T…` address**, EVM tokens only to the `0x…` address.

⭐ Can't donate? **Star the repo** — it helps other people find Chandler.

## 📄 License

[MIT](LICENSE)
