<div align="center">

# 🔎 Chandler

### Быстрая проверка балансов Bitcoin- и Ethereum-кошельков — свой API, проверка файлами, кабинет клиента

[English](README.md) · **Русский**

[![Release](https://img.shields.io/github/v/release/rossoman/chandler-wallet-balance-checker?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/rossoman/chandler-wallet-balance-checker/total?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/releases)
[![License: MIT](https://img.shields.io/github/license/rossoman/chandler-wallet-balance-checker?style=flat-square)](LICENSE)
[![Stars](https://img.shields.io/github/stars/rossoman/chandler-wallet-balance-checker?style=flat-square)](https://github.com/rossoman/chandler-wallet-balance-checker/stargazers)
<br>
![Go](https://img.shields.io/badge/Go-API-00ADD8?style=flat-square&logo=go)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel)
![Filament](https://img.shields.io/badge/Filament-5-FDAE4B?style=flat-square)
![Networks](https://img.shields.io/badge/Bitcoin%20%7C%20Ethereum-lightgrey?style=flat-square)

[**⬇️ Скачать**](https://github.com/rossoman/chandler-wallet-balance-checker/releases/latest) ·
[**🚀 Быстрый старт**](#start) ·
[**🔌 API**](#api) ·
[**❓ Вопросы**](#faq) ·
[**💖 Поддержать**](#donate)

</div>

---

У вас есть список адресов — сто штук или сто миллионов — и нужно узнать, **на каких из них есть монеты**.
Chandler загружает в память дамп балансов всех непустых адресов Bitcoin и Ethereum и отвечает прямо оттуда:
без своей ноды, без чужих API и без лимитов, кроме тех, что вы поставили сами.

| | |
|---|---|
| ⚡ **Быстро** | Go API поверх индекса в памяти: от 100 000 запросов в секунду на одном сервере, 100 млн адресов из файла — примерно за 30 секунд |
| 🪙 **Bitcoin + Ethereum** | Legacy `1…`, P2SH `3…`, SegWit `bc1q…`, Taproot `bc1p…`, ETH `0x…` — сеть определяется по виду адреса |
| ✅ **Настоящая проверка** | base58check, bech32 / bech32m (BIP-173/350), контрольная сумма EIP-55 — опечатка даёт `valid: false`, а не «баланс 0» |
| 📦 **Пакетные проверки** | batch-запросы, приём списков любого размера без ожидания ответа, загрузка файлов до 20 ГБ с докачкой; в результате — только адреса с балансом |
| 🧮 **Точные числа** | сатоши и wei целыми числами, без float |
| 🔑 **API-ключи** | бесплатный доступ с лимитом на IP, платные ключи без ограничений и со сроком действия, статистика расхода |
| 👤 **Кабинет клиента** | ссылки-приглашения с пробным периодом, пакетная проверка в браузере, «Ваши кошельки», выгрузка CSV |
| 📣 **Telegram** | бот сообщает об окончании проверки и присылает найденные адреса файлом |
| 🛠️ **Админка** | Filament: ключи, клиенты, задания, журнал проверок, итоги |
| 🌍 **Английский и русский** | сайт, кабинет, документация, админка и сообщения бота; язык берётся из браузера, переключателя или `APP_LOCALE` |
| 🔄 **Обновление без простоя** | соберите индекс из свежего дампа — работающий сервер подменит базу сам |

## 🧱 Как это устроено

```
            ┌────────────── nginx ──────────────┐
 /api/ ───▶ │  Go API  (cmd/checker)            │  индекс всех адресов с балансом в памяти
            │  check · batch · batches · jobs   │  ← storage/app/data/<сеть>.idx
            ├───────────────────────────────────┤
 остальное ▶│  Laravel Octane + Filament        │  сайт, кабинет, админка, документация
            └───────────────────────────────────┘
                     MySQL: ключи, расход, задания, найденные кошельки      Redis: кэш, одноразовые коды
```

- База адресов живёт **только в Go**: `checker build` собирает из дампа компактную хэш-таблицу
  (`<сеть>.idx`, с CRC32C), сервер загружает её в память. В MySQL база не хранится.
- Память: около 2.6 ГБ на Bitcoin и 8.2 ГБ на Ethereum, на время подмены индекса сети — вдвое.
- Пока индекс сети не загружен, API отвечает `503`, а не «баланс 0».

<a id="start"></a>

## 🚀 Быстрый старт

Нужны: PHP 8.3+, Composer, Go 1.27+, MySQL 8, Redis.

```bash
git clone https://github.com/rossoman/chandler-wallet-balance-checker.git
cd chandler-wallet-balance-checker

composer install
cp .env.example .env && php artisan key:generate
# в .env: DB_CONNECTION=mysql и DB_*, ADMIN_EMAIL / ADMIN_PASSWORD,
#         CHECKER_GO_BIN=/полный/путь/к/go/bin/checker
#         по желанию: APP_LOCALE=en|ru (язык по умолчанию), CHECKER_DISPLAY_TZ=UTC (часовой пояс для людей)
php artisan migrate
php artisan db:seed                      # создаёт админа

(cd go && go build -o bin/checker ./cmd/checker)   # или возьмите готовый бинарник из Releases

# загрузить пример базы из репозитория (несколько известных богатых адресов)
php artisan wallets:import database/sample-wallets.tsv

go/bin/checker -env .env -listen 127.0.0.1:8096 &   # API
php artisan serve                                    # сайт и админка
```

- Сайт: `http://127.0.0.1:8000/`, админка: `/admin`, документация для клиентов: `/docs`
- API: `curl http://127.0.0.1:8096/api/v1/check/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo`

## 🗄️ Загрузка базы адресов

```bash
php artisan wallets:import bitcoin.tsv.gz --as-of=2026-11-03T20:58:29Z
php artisan wallets:import ethereum.tsv.gz --network=ethereum --as-of=2026-11-03T19:59:23Z
```

- Формат: `адрес<TAB>баланс` по строке, TSV или `.gz`. Bitcoin — в сатоши, Ethereum — в wei
  (адрес с `0x` или без). Именно в таком виде отдаются [дампы Blockchair](https://blockchair.com/dumps).
- `--as-of` — дата, на которую актуальны балансы; она возвращается в каждом ответе.
- Сверка печатается сразу после сборки: строк в дампе, адресов, сумма.
- Работающий сервер замечает новый файл и подменяет индекс без простоя.

Команда — обёртка над `checker build -network … -in … -data storage/app/data`.

<a id="api"></a>

## 🔌 API

```
GET  /api/v1/check/{address}
POST /api/v1/check            {"address": "..."}
POST /api/v1/check/batch      {"addresses": ["...", "..."]}

# приём списка любого размера без ожидания ответа (только с ключом): JSON, текст или .gz
POST /api/v1/batches?name=...        → 202 {"id", "status_url", "result_url"}
#   или {"groups": [{"id", "comment", "addresses": [...]}]} — у найденного адреса останутся group_id и comment

# проверка файлом с докачкой (только с ключом)
POST /api/v1/jobs                    {"filename": "...", "size": <байт>}
PUT  /api/v1/jobs/{id}/chunk?offset=N    часть файла до 8 МБ; 409 → {"uploaded": N}
GET  /api/v1/jobs/{id}               статус и итоги, result_url когда готово
GET  /api/v1/jobs/{id}/result        found.csv.gz — только адреса с балансом
GET  /api/v1/jobs/{id}/groups        итоги по группам
GET  /api/v1/jobs                    последние 50 заданий
```

Ответ:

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

- `valid` — адрес корректен: формат и контрольная сумма.
- `found` — адрес есть в базе. Валидный адрес, которого в базе нет, отдаётся с балансом `0`.
- `balance` у Ethereum — **строка** в wei: значения больше 2^53 нельзя точно передать числом в JSON.

| | Лимит | Адресов в batch |
|---|---|---|
| Без ключа | `CHECKER_API_RATE_LIMIT` запросов в минуту на IP (120); `0` — только с ключом | `CHECKER_BATCH_MAX` (100) |
| С ключом | без ограничений | `CHECKER_BATCH_MAX_KEY` (1000) |

Ключ передаётся заголовком `X-API-Key: wc_…` или `Authorization: Bearer wc_…`. Ключи выпускаются в админке,
показываются один раз, в базе хранится только sha256.

Готовые клиенты для проверки файлом — загрузка частями, докачка, ожидание и скачивание результата:
[`check-file.py`](public/clients/check-file.py) (Python 3 без пакетов) и
[`check-file.sh`](public/clients/check-file.sh) (bash + curl).

```bash
export WC_API=https://ваш-хост/api/v1
export WC_API_KEY=wc_...
python3 check-file.py addresses.txt
```

## 📣 Уведомления в Telegram

Пропишите в `.env` `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET` (любая случайная строка) и при желании
`TELEGRAM_BOT_USERNAME`, выполните `php artisan telegram:webhook` и перезапустите Go-сервис. Клиент подключает
чат или группу из кабинета; бот пишет сразу после окончания проверки и прикладывает найденные адреса файлом `.txt`.

## 🚢 Продакшен

- **Octane**: `php artisan octane:install --server=roadrunner`, затем
  `php artisan octane:start --server=roadrunner --port=8095 --workers=auto --max-requests=10000`.
- **nginx**: `/api/` идёт в Go API, `/api/v1/jobs` и всё остальное — в Octane; файлы результатов отдаёт сам
  nginx через `X-Accel-Redirect`. См. [`deploy/nginx/crypto.conf`](deploy/nginx/crypto.conf).
- **systemd**: [`deploy/systemd/`](deploy/systemd) — юниты Go API и Octane с настройками OOM и потолком памяти.
- **Скрипт деплоя**: [`bin/deploy`](bin/deploy) — тесты → выкладка закоммиченного `HEAD` → миграции → атомарное
  переключение → проверка здоровья с автоматическим откатом. Настраивается переменными `DEPLOY_*`:

```bash
DEPLOY_HOST=example.com bin/deploy
DEPLOY_HOST=example.com bin/deploy rollback
```

## 🧪 Тесты

```bash
php artisan test              # нужна MySQL-база crypto_test, см. phpunit.xml
cd go && go test ./...
```

<a id="faq"></a>

## ❓ Вопросы

<details>
<summary><b>Где взять балансы?</b></summary>

Из любого дампа в формате `адрес<TAB>баланс` — например, из ежедневных дампов Blockchair по адресам Bitcoin и
Ethereum или из собственной выгрузки с ноды. Сам Chandler ничего не скачивает.
</details>

<details>
<summary><b>Насколько свежие балансы?</b></summary>

Настолько, насколько свеж ваш дамп. В каждом ответе есть `as_of` — дата, на которую актуальна база.
Новый дамп можно загрузить в любой момент, сервер подменит индекс без перезапуска.
</details>

<details>
<summary><b>Показывает ли он токены и историю транзакций?</b></summary>

Нет — только баланс основной монеты (BTC, ETH) на дату дампа. За счёт этого он и работает так быстро.
</details>

<details>
<summary><b>Сколько нужно памяти?</b></summary>

Около 11 ГБ на оба полных индекса, порядка 24 ГБ под нагрузкой и ещё размер одного индекса на время его
подмены. Пример базы из репозитория запускается на ноутбуке.
</details>

<details>
<summary><b>Хранятся ли проверенные адреса?</b></summary>

Присланный список удаляется сразу после проверки. Результаты хранятся 7 дней; задания без находок удаляются
через сутки. В «Ваши кошельки» попадают только адреса с балансом.
</details>

## 📚 Ссылки

- Форматы адресов: [BIP-173 (bech32)](https://github.com/bitcoin/bips/blob/master/bip-0173.mediawiki) ·
  [BIP-350 (bech32m)](https://github.com/bitcoin/bips/blob/master/bip-0350.mediawiki) ·
  [EIP-55](https://eips.ethereum.org/EIPS/eip-55)
- Соседний проект: [Monica](https://github.com/rossoman/monica-bip39-recovery) — восстановление сид-фразы BIP39
- Нашли ошибку или есть идея? [Создайте issue](https://github.com/rossoman/chandler-wallet-balance-checker/issues)

<a id="donate"></a>

## 💖 Поддержать проект

<div align="center">

**Chandler сэкономил вам время или деньги? Небольшой донат поможет проекту жить.** 🙏

<table>
  <tr>
    <th>₿ Bitcoin</th>
    <th>Ξ Ethereum и EVM</th>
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
> Проверьте сеть перед отправкой: **TRC-20 — только на адрес `T…`**, EVM-токены — только на `0x…`.

⭐ Нет возможности задонатить? **Поставьте звезду** — так Chandler проще найти другим.

## 📄 Лицензия

[MIT](LICENSE)
