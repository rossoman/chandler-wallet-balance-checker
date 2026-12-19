@extends('layouts.site')

@section('title', 'API — документация')
@section('og_title', 'Wallet Checker API — документация')
@section('og_description', 'Проверка Bitcoin и Ethereum адресов: один адрес, пакет до 1000, проверка файлом на сотни миллионов адресов.')
@section('main_class', 'wide docs')

@php($api = url('/api/v1'))
@php($key = 'wc_ваш_ключ')

@section('head')
    <style>
        .docs h2 { font-size: 20px; margin: 36px 0 8px; }
        .docs h3 { font-size: 16px; margin: 22px 0 6px; }
        .docs p, .docs li { font-size: 15px; }
        .docs pre { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px;
                    overflow-x: auto; font: 13px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; margin: 8px 0 14px; }
        .docs code { font: 13px ui-monospace, SFMono-Regular, Menlo, monospace; background: var(--card);
                     border: 1px solid var(--border); border-radius: 5px; padding: 1px 5px; }
        .docs pre code { border: 0; padding: 0; background: none; }
        .docs nav { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 14px; margin: 0 0 8px; }
        .docs a { color: inherit; }
        .docs .tbl td, .docs .tbl th { font-size: 14px; }
        .docs details { margin: 8px 0 14px; }
        .docs summary { cursor: pointer; font-size: 14px; color: var(--muted); }
    </style>
@endsection

@section('content')
    <div class="topbar">
        <div>
            <h1>API</h1>
            <p class="lead" style="margin:0">Проверка Bitcoin и Ethereum адресов: формат и баланс по базе.</p>
        </div>
        <a href="{{ route('home') }}" class="muted" style="font-size:14px">← Проверить адрес</a>
    </div>

    <nav>
        <a href="#key">Ключ</a> <a href="#one">Один адрес</a> <a href="#batch">Пакет</a>
        <a href="#async">Отправить и не ждать</a> <a href="#file">Проверка файлом</a> <a href="#answer">Ответ</a> <a href="#errors">Ошибки</a> <a href="#limits">Ограничения</a>
    </nav>

    <h2 id="key">Ключ</h2>
    <p>Ключ выпускается в кабинете клиента (раздел «API» → «Выпустить новый ключ») и показывается один раз.
        Передаётся заголовком — в адресе запроса ключ не принимается:</p>
    <pre><code>X-API-Key: {{ $key }}
# или
Authorization: Bearer {{ $key }}</code></pre>
    <p>С действующим ключом ограничений по числу запросов и адресов нет. Без ключа работают только
        <a href="#one">проверка одного адреса</a> и <a href="#batch">пакет</a>, с лимитом по IP.</p>

    <h2 id="one">Один адрес</h2>
    <pre><code>curl -H "X-API-Key: {{ $key }}" {{ $api }}/check/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo</code></pre>
    <p>То же через POST: <code>POST {{ $api }}/check</code> с телом <code>{"address": "…"}</code>.</p>

    <h2 id="batch">Пакет — до 1000 адресов за запрос</h2>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]}' \
  {{ $api }}/check/batch</code></pre>
    <p>Ответ — <code>{"data": [...]}</code> в том же порядке, по одному объекту на адрес (см. <a href="#answer">ответ</a>),
        включая адреса без баланса и невалидные. Bitcoin и Ethereum можно смешивать в одном запросе.</p>

    <h2 id="async">Отправить адреса и не ждать ответа</h2>
    <p>Отдаёте список, сразу получаете номер задания. Сервер проверяет список в фоне, результат забираете потом,
        когда удобно. В результате <b>только адреса с балансом</b>. Список любого размера, в одном запросе.
        Проверка начинается, пока список ещё передаётся.</p>
    <pre><code># JSON
curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]}' \
  {{ $api }}/batches

# или текстом — по адресу в строке (можно .gz); name — как назвать задание
curl -H "X-API-Key: {{ $key }}" -X POST -T addresses.txt "{{ $api }}/batches?name=addresses.txt"

# JSON из файла — так же через -T
curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" -X POST -T groups.json {{ $api }}/batches

{"id": 124, "status": "processing", "bytes": 4096000000,
 "status_url": "{{ $api }}/jobs/124", "result_url": "{{ $api }}/jobs/124/result"}</code></pre>
    <p>Файл отправляйте через <code>-T</code> (<code>-X POST</code> обязателен — иначе curl пошлёт PUT): curl читает его
        по ходу передачи. <code>--data-binary @файл</code> и <code>-d @файл</code> сначала грузят весь файл в память
        и на больших списках падают с <code>out of memory</code>.</p>
    <p>Ответ <code>202</code> приходит, как только список принят целиком. Дальше — как у проверки файлом:
        <a href="#status">статус</a> по <code>status_url</code>, когда <code>status</code> = <code>done</code> —
        <a href="#result">результат</a> по <code>result_url</code>. Все задания — <code>GET {{ $api }}/jobs</code>.</p>
    <p>Если связь оборвалась во время передачи, задание получает статус <code>failed</code>. Список нужно отправить заново.
        Для многогигабайтных файлов на нестабильной связи удобнее <a href="#file">проверка файлом</a>: она докачивает с места обрыва.</p>
    <p><b>Делить список на части не нужно.</b> Ограничения в 5000 или 1000 адресов здесь нет: отправьте всё одним запросом
        (до {{ intdiv(config('checker.job_max_bytes'), 1024 ** 3) }} ГБ) — одно задание, один файл результата и одно уведомление в Telegram.
        Делить имеет смысл, только если списки появляются постепенно или связь нестабильная.</p>

    <h3 id="groups">Группы: id и комментарий у каждого найденного адреса</h3>
    <p>Адреса можно прислать группами — например, по офисам или по источникам. Проверяется всё одним заданием,
        а в результате у каждого адреса с балансом указаны <code>id</code> и <code>comment</code> его группы.
        Число групп в запросе не ограничено (хоть по группе на каждый кошелёк), <code>id</code> — до 191 символа,
        <code>comment</code> — до 1000.</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" -d '{"groups": [
    {"id": "a1f3", "comment": "office", "addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]},
    {"id": "b7c9", "comment": "home",   "addresses": ["bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97"]}
  ]}' {{ $api }}/batches

{"id": 125, "status": "processing", "addresses": 3, "groups": 2,
 "status_url": "{{ $api }}/jobs/125", "result_url": "{{ $api }}/jobs/125/result",
 "groups_url": "{{ $api }}/jobs/125/groups"}</code></pre>
    <p>В файле результата у таких заданий два дополнительных столбца:</p>
    <pre><code>address,network,balance,balance_formatted,as_of,group_id,comment
34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00,a1f3,office</code></pre>
    <p>Итоги по группам, где что-то нашлось, — <code>GET {{ $api }}/jobs/125/groups</code> (по 1000 групп на страницу,
        следующая — по <code>next_page_url</code>). Группы без находок не хранятся: их число — в поле <code>groups</code>
        статуса задания.</p>
    <pre><code>{"status": "done", "next_page_url": null, "data": [
  {"id": "a1f3", "comment": "office", "addresses": 2, "found": 2,
   "btc": "248 597.59", "eth": "1 996 008.39", "btc_sat": 24859759262947, "eth_wei": "1996008388804809924901602"},
  {"id": "b7c9", "comment": "home", "addresses": 1, "found": 1, ...}]}</code></pre>
    <p>Прежние форматы (<code>{"addresses": [...]}</code>, массив, текст) работают как раньше. Если в одном теле есть и
        <code>groups</code>, и <code>addresses</code>, <code>groups</code> должно идти первым.</p>

    <h2 id="file">Проверка файлом — любой объём, с докачкой</h2>
    <p>Для больших списков: загружаете файл, сервер проверяет его ещё во время загрузки и отдаёт
        <b>только адреса с балансом</b>. 100 млн адресов проверяются примерно за 30 секунд — дольше идёт сама загрузка.
        Задания видны и в кабинете, в разделе «Проверка файлом».</p>
    <p>Файл: <code>.txt</code>, <code>.csv</code>, <code>.tsv</code> или <code>.gz</code>, по адресу в строке.
        Если в строке несколько столбцов (через запятую, табуляцию, <code>;</code> или пробел), берётся первый. Заголовок и пустые строки не мешают.</p>

    <h3>Готовый скрипт</h3>
    <p>Делает всё сам: загружает частями, докачивает после обрыва, ждёт окончания и скачивает результат.</p>
    <pre><code># Python 3, без сторонних пакетов
curl -O {{ url('/clients/check-file.py') }}
export WC_API={{ url('/api/v1') }}
export WC_API_KEY={{ $key }}
python3 check-file.py addresses.txt

# или bash + curl
curl -O {{ url('/clients/check-file.sh') }} && chmod +x check-file.sh
./check-file.sh addresses.txt</code></pre>
    <p>Если загрузка прервалась, запустите скрипт ещё раз с номером задания — он продолжит с места обрыва:
        <code>python3 check-file.py addresses.txt 123</code>.</p>
    <details><summary>Текст check-file.py</summary><pre><code>{{ file_get_contents(public_path('clients/check-file.py')) }}</code></pre></details>
    <details><summary>Текст check-file.sh</summary><pre><code>{{ file_get_contents(public_path('clients/check-file.sh')) }}</code></pre></details>

    <h3>По шагам</h3>
    <p><b>1. Создать задание</b> — имя и точный размер файла в байтах:</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"filename": "addresses.txt", "size": 4096000000}' {{ $api }}/jobs

{"id": 123, "uploaded": 0, "chunk": 8388608, "upload_url": "{{ $api }}/jobs/123/chunk", ...}</code></pre>

    <p><b>2. Загрузить файл частями</b> по порядку, каждая не больше <code>chunk</code> (8 МБ).
        В <code>offset</code> — с какого байта файла начинается часть:</p>
    <pre><code>curl -X PUT -H "X-API-Key: {{ $key }}" -H "Content-Type: application/octet-stream" \
  --data-binary @part-0001 "{{ $api }}/jobs/123/chunk?offset=8388608"

{"uploaded": 16777216}</code></pre>
    <p>Ответ <code>409</code> с <code>{"uploaded": N}</code> значит, что сервер ждёт часть с байта <code>N</code>.
        Так бывает после обрыва. Отправьте часть с этого места, и загрузка продолжится.
        Когда <code>uploaded</code> равно размеру файла, загрузка закончена.</p>

    <p id="status"><b>3. Следить за ходом</b>: раз в несколько секунд запрашивать статус.</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" {{ $api }}/jobs/123

{"id": 123, "status": "processing", "progress": 0.42, "lines": 41000000, "valid": 40990000, "found": 1520,
 "btc": "12.5", "eth": "3.1", "btc_sat": 1250000000, "eth_wei": "3100000000000000000", "result_url": null, ...}</code></pre>
    <table class="tbl">
        <tr><th>status</th><th></th></tr>
        <tr><td class="mono">uploading</td><td>файл загружается, проверка уже идёт</td></tr>
        <tr><td class="mono">processing</td><td>загрузка закончена, сервер дочитывает остаток</td></tr>
        <tr><td class="mono">done</td><td>готово, результат по <code>result_url</code></td></tr>
        <tr><td class="mono">failed</td><td>ошибка, текст в <code>error</code></td></tr>
        <tr><td class="mono">expired</td><td>прошло 7 дней, результат удалён</td></tr>
    </table>
    <p style="margin-top:12px"><code>lines</code> — строк проверено, <code>valid</code> — из них валидных адресов,
        <code>found</code> — с балансом; <code>btc_sat</code> и <code>eth_wei</code> — точные суммы найденного.
        Список последних 50 заданий — <code>GET {{ $api }}/jobs</code>.</p>

    <p id="result"><b>4. Скачать результат</b> — только адреса с балансом:</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -o found.csv.gz {{ $api }}/jobs/123/result

address,network,balance,balance_formatted,as_of
34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00
0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8,ethereum,1996008388804809924901602,1996008.388804809924901602,2026-11-03T19:59:23+00:00</code></pre>
    <p><code>balance</code> — в сатоши для Bitcoin и в wei для Ethereum, <code>balance_formatted</code> — в BTC и ETH.
        Присланные адреса на сервере не остаются: список удаляется сразу после проверки.</p>
    <p><b>Сколько хранится.</b> Если нашлись адреса с балансом — 7 дней: статус, файл результата и итоги по группам
        (с <code>id</code> и <code>comment</code>). Если не нашлось ничего — задание удаляется через сутки,
        после этого его статус отвечает <code>404</code>.</p>

    <h2 id="answer">Ответ по адресу</h2>
    <pre><code>{
  "address": "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo",
  "valid": true,
  "network": "bitcoin",
  "type": "p2sh",
  "found": true,
  "balance": 24859759262947,
  "balance_btc": "248597.59262947",
  "as_of": "2026-11-03T20:58:29+00:00"
}</code></pre>
    <ul>
        <li><code>valid</code> — адрес корректен: формат и контрольная сумма. Для Bitcoin — base58check и bech32/bech32m,
            для Ethereum — EIP-55. Адрес Ethereum со смешанным регистром и неверной контрольной суммой — <code>false</code>, обычно это опечатка.</li>
        <li><code>found</code> — адрес есть в базе. Валидный адрес, которого в базе нет, приходит с балансом <code>0</code>.</li>
        <li><code>balance</code> у Bitcoin — целое число в сатоши, <code>balance_btc</code> — строкой.</li>
        <li><code>balance</code> у Ethereum — <b>строка</b> в wei (числа больше 2<sup>53</sup> в JSON теряют точность), <code>balance_eth</code> — строкой.
            Адрес возвращается в записи EIP-55.</li>
        <li><code>as_of</code> — на какую дату актуальна база.</li>
    </ul>

    <h2 id="errors">Ошибки</h2>
    <table class="tbl">
        <tr><th>Код</th><th>Когда</th></tr>
        <tr><td class="mono">401</td><td>нет ключа (для заданий) или такого ключа нет — <code>Invalid API key.</code></td></tr>
        <tr><td class="mono">403</td><td>ключ отключён или срок доступа закончился</td></tr>
        <tr><td class="mono">404</td><td>задания нет или оно чужое; результат ещё не готов</td></tr>
        <tr><td class="mono">409</td><td>часть файла не с того места — в ответе <code>uploaded</code>, откуда продолжать</td></tr>
        <tr><td class="mono">422</td><td>неверный запрос: не тот тип файла, слишком много адресов в пакете, пустая часть</td></tr>
        <tr><td class="mono">429</td><td>без ключа — превышен лимит запросов с IP; на пробном доступе — больше 3 заданий (файлов и списков) одновременно</td></tr>
        <tr><td class="mono">503</td><td>сервис перезапускается и загружает базу (несколько секунд) — повторите запрос</td></tr>
    </table>
    <p style="margin-top:10px">Текст ошибки — в поле <code>message</code>.</p>

    <h2 id="limits">Ограничения</h2>
    <table class="tbl">
        <tr><th></th><th>С ключом</th><th>Без ключа</th></tr>
        <tr><td>Запросов</td><td>без ограничений</td><td>{{ config('checker.api_rate_limit') }} в минуту с одного IP</td></tr>
        <tr><td>Адресов в одном пакетном запросе</td><td>до 1000, запросов — сколько угодно</td><td>до 100</td></tr>
        <tr><td>Отправить и не ждать, проверка файлом</td><td>без ограничений по числу заданий; список или файл до {{ intdiv(config('checker.job_max_bytes'), 1024 ** 3) }} ГБ</td><td>—</td></tr>
    </table>
    <p class="muted" style="font-size:14px;margin-top:10px">На пробном доступе — не больше 3 проверок файлом одновременно.
        Размер пакета и файла ограничен только размером одного запроса: больше адресов — больше запросов или несколько файлов.</p>
@endsection
