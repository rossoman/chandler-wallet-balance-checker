# Go API

The whole API (`/api/v1/check…`, `/api/v1/batches`, file checks) and the address database. Laravel handles the
site, the dashboard, the admin panel and file uploads; both share the same `.env` and MySQL database.

```bash
go test ./...
go build -o bin/checker ./cmd/checker

bin/checker build -network bitcoin -in ../database/sample-wallets.tsv -data ../storage/app/data   # build an index from a dump
bin/checker -env ../.env -listen 127.0.0.1:8096                                                 # run the server
go run ./cmd/bench -url http://127.0.0.1:8096 -sample sample.tsv -c 128 -n 300000               # benchmark
```

- **Index**: `checker build` turns an `address<TAB>balance` dump into a compact hash table and writes it to
  `<network>.idx` (exactly as it sits in memory, with a CRC32C) plus a `<network>.json` summary. A Bitcoin key is
  the address type and its raw hash (20/32 bytes); an Ethereum slot is 32 bytes: a 20-byte address plus a 96-bit
  balance. The server notices a new file and swaps the index atomically. `GET /status` shows the statistics.
- **Settings** are read from the Laravel `.env`: `DB_*`, `APP_URL`, `CHECKER_API_RATE_LIMIT`, `CHECKER_BATCH_MAX`,
  `CHECKER_BATCH_MAX_KEY`, `CHECKER_LOG_LOOKUPS`, `CHECKER_JOB_MAX_BYTES`, `CHECKER_DISPLAY_TZ`, `TELEGRAM_*`.
- **Keys**: `X-API-Key` or `Authorization: Bearer`. The `api_keys` table is re-read every 5 seconds and keys are
  matched by sha256. Usage is accumulated in memory and written to `api_usage` every 2 seconds (UTC days); if a
  write fails, the counters are not lost.
- **Rate limit** per IP for requests without a key is kept in process memory. Behind nginx the client IP is taken
  from `X-Forwarded-For`.
- **Lookup log** is written in the background in batches. Under load a request waits for room in the queue, so
  no rows are lost.
- **Addresses** are validated with base58check, bech32 / bech32m (BIP-173/350 test vectors) and EIP-55
  (Keccak-256).
- **Telegram**: when a check finishes, subscribed chats (`telegram_chats`) get the summary and a file with the
  addresses found, in the chat's language (`locale`: `en` or `ru`); times are shown in `CHECKER_DISPLAY_TZ`
  (default `UTC`).
