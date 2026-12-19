# Go API

Весь API (`/api/v1/check…`, `/api/v1/batches`, проверка файлов) и база адресов. Laravel отвечает за сайт,
кабинет, админку и приём файлов; `.env` и MySQL у них общие.

```bash
go test ./...
go build -o bin/checker ./cmd/checker

bin/checker build -network bitcoin -in ../database/sample-wallets.tsv -data ../storage/app/data   # индекс из дампа
bin/checker -env ../.env -listen 127.0.0.1:8096                                                 # сервер
go run ./cmd/bench -url http://127.0.0.1:8096 -sample sample.tsv -c 128 -n 300000               # замер
```

- **Индекс**: `checker build` собирает из дампа `адрес<TAB>баланс` компактную хэш-таблицу и пишет её в
  `<сеть>.idx` (в том виде, в каком она лежит в памяти, с CRC32C) плюс сводку `<сеть>.json`. Ключ Bitcoin — тип
  адреса и его сырой хэш (20/32 байта); слот Ethereum — 32 байта: адрес 20 + баланс 96 бит. Сервер замечает
  новый файл и подменяет индекс атомарно. `GET /status` показывает статистику.
- **Настройки** читаются из Laravel `.env`: `DB_*`, `APP_URL`, `CHECKER_API_RATE_LIMIT`, `CHECKER_BATCH_MAX`,
  `CHECKER_BATCH_MAX_KEY`, `CHECKER_LOG_LOOKUPS`, `CHECKER_JOB_MAX_BYTES`, `TELEGRAM_*`.
- **Ключи**: `X-API-Key` или `Authorization: Bearer`. Таблица `api_keys` перечитывается каждые 5 секунд,
  сверяется sha256. Расход копится в памяти и раз в 2 секунды пишется в `api_usage` (сутки UTC); если запись не
  удалась, счётчики не теряются.
- **Лимит** запросов на IP для запросов без ключа хранится в памяти процесса. За nginx IP клиента берётся из
  `X-Forwarded-For`.
- **Журнал** проверок пишется в фоне пачками. Под нагрузкой запрос ждёт место в очереди, записи не теряются.
- **Адреса** проверяются по base58check, bech32 / bech32m (векторы BIP-173/350) и EIP-55 (Keccak-256).
