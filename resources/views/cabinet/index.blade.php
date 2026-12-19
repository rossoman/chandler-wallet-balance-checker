@extends('layouts.site')

@section('title', 'Кабинет — Wallet Checker')
@section('main_class', 'wide')
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@php
    use App\Models\CheckedWallet;
    use App\Support\Btc;
    use App\Support\Eth;
    use App\Support\LocalTime;

    $usable = $client->isUsable();
    $exp = $client->expires_at;
    $daysLeft = $exp ? max(0, (int) ceil(now()->diffInHours($exp, false) / 24)) : null;
@endphp

@section('content')
    <div class="topbar">
        <div>
            <h1 style="margin:0">Кабинет</h1>
            <div class="muted">{{ $client->name }}</div>
        </div>
        <form method="post" action="{{ route('cabinet.logout') }}">
            @csrf
            <button type="submit" class="secondary">Выйти</button>
        </form>
    </div>

    {{-- Доступ --}}
    @if (! $usable)
        <div class="notice bad">
            @if (! $client->active)
                Доступ отключён. Свяжитесь с нами, чтобы продолжить.
            @else
                {{ $client->isTrial() ? 'Пробный период' : 'Оплаченный период' }} закончился {{ LocalTime::format($exp, 'd.m.Y') }}. Свяжитесь с нами, чтобы продлить доступ.
            @endif
        </div>
    @elseif ($client->isTrial())
        <div class="notice">Пробный период до {{ LocalTime::format($exp, 'd.m.Y') }} — осталось {{ \App\Http\Controllers\Cabinet\CabinetController::days($daysLeft) }}. Без ограничений на число проверок.</div>
    @elseif ($exp)
        <div class="notice">Доступ оплачен до {{ LocalTime::format($exp, 'd.m.Y') }}. Без ограничений на число проверок.</div>
    @else
        <div class="notice">Бессрочный доступ без ограничений на число проверок.</div>
    @endif

    <div class="stats">
        <div class="stat"><span>Проверено в этом месяце</span><b>{{ number_format($usedThisMonth, 0, '.', ' ') }}</b></div>
        <div class="stat"><span>Ваши BTC-кошельки · {{ number_format($totals['bitcoin']['addresses'], 0, '.', ' ') }}</span><b>{{ Btc::short((int) $totals['bitcoin']['total']) }} BTC</b></div>
        <div class="stat"><span>Ваши ETH-кошельки · {{ number_format($totals['ethereum']['addresses'], 0, '.', ' ') }}</span><b>{{ Eth::short($totals['ethereum']['total']) }} ETH</b></div>
    </div>

    {{-- Telegram --}}
    <section class="card" id="telegram">
        <h2>Уведомления в Telegram</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            Бот напишет, когда закончится проверка файлом или списком через API, и пришлёт файл .txt с найденными адресами.
            Предупредит и о том, что доступ скоро закончится. Подключить можно несколько чатов: себя, коллег, группу.
        </p>
        @if (session('telegram_error'))
            <div class="notice bad">{{ session('telegram_error') }}</div>
        @endif
        @foreach ($telegramChats as $chat)
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px">
                <b style="min-width:140px">{{ $chat->title ?? 'Чат '.$chat->chat_id }}</b>
                <form method="post" action="{{ route('cabinet.telegram.update', $chat->id) }}" style="margin:0">
                    @csrf @method('patch')
                    <select name="notify" onchange="this.form.submit()" aria-label="Когда присылать">
                        @foreach (\App\Models\TelegramChat::MODES as $mode => $label)
                            <option value="{{ $mode }}" @selected($chat->notify === $mode)>{{ $label }}</option>
                        @endforeach
                    </select>
                </form>
                <form method="post" action="{{ route('cabinet.telegram.destroy', $chat->id) }}" style="margin:0"
                      onsubmit="return confirm('Отключить уведомления в этом чате?')">
                    @csrf @method('delete')
                    <button type="submit" class="secondary">Отключить</button>
                </form>
            </div>
        @endforeach
        @if ($telegramReady)
            <form method="post" action="{{ route('cabinet.telegram.link') }}" target="_blank" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
                @csrf
                <button type="submit" @class(['secondary' => $telegramChats->isNotEmpty()])>{{ $telegramChats->isEmpty() ? 'Подключить Telegram' : 'Подключить ещё чат' }}</button>
                <button type="submit" name="group" value="1" class="secondary">Подключить группу</button>
            </form>
            <p class="muted" style="font-size:13px;margin:10px 0 0">
                Откроется бот — нажмите в нём «Запустить» (для группы — выберите группу). Потом обновите эту страницу: чат появится в списке.
            </p>
        @else
            <p class="muted" style="font-size:14px;margin:0">Скоро будет доступно.</p>
        @endif
    </section>

    {{-- Пакетная проверка --}}
    <section class="card">
        <h2>Пакетная проверка</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            До {{ number_format($maxAddresses, 0, '.', ' ') }} адресов за раз: по одному в строке, через пробел или запятую. Bitcoin и Ethereum можно вперемешку.
        </p>
        <form method="post" action="{{ route('cabinet.check') }}">
            @csrf
            <textarea name="addresses" spellcheck="false" placeholder="34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo&#10;bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2&#10;0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8" @disabled(! $usable)>{{ $input }}</textarea>
            <div class="row" style="margin-top:10px">
                <button type="submit" @disabled(! $usable)>Проверить</button>
                <button type="submit" name="format" value="csv" class="secondary" @disabled(! $usable)>Скачать CSV</button>
            </div>
        </form>

        @if ($error)
            <div class="notice bad">{{ $error }}</div>
        @endif

        @if ($results)
            <div class="stats">
                <div class="stat"><span>Адресов</span><b>{{ number_format($summary['total'], 0, '.', ' ') }}</b></div>
                <div class="stat"><span>Валидных</span><b>{{ number_format($summary['valid'], 0, '.', ' ') }}</b></div>
                <div class="stat"><span>С балансом в базе</span><b>{{ number_format($summary['found'], 0, '.', ' ') }}</b></div>
                <div class="stat"><span>Сумма BTC</span><b>{{ Btc::short($summary['btc_sat']) }}</b></div>
                <div class="stat"><span>Сумма ETH</span><b>{{ Eth::short($summary['eth_wei']) }}</b></div>
            </div>
            <div class="scroll">
                <table class="tbl">
                    <thead><tr><th>Адрес</th><th>Сеть</th><th style="text-align:right">Баланс</th><th>В базе</th></tr></thead>
                    <tbody>
                    @foreach ($results as $r)
                        <tr>
                            <td class="mono">{{ $r['address'] }}</td>
                            @if ($r['valid'])
                                <td>{{ $r['network'] === 'ethereum' ? 'ETH' : 'BTC · '.strtoupper($r['type']) }}</td>
                                <td class="num">{{ $r['network'] === 'ethereum' ? $r['balance_eth'] : $r['balance_btc'] }}</td>
                                <td>{{ $r['found'] ? 'да' : '—' }}</td>
                            @else
                                <td colspan="3"><span class="badge bad">невалидный</span></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if ($results[0]['as_of'] ?? null)
                <p class="muted" style="font-size:13px;margin:10px 0 0">Балансы на {{ LocalTime::format($results[0]['as_of'], 'd.m.Y') }}.</p>
            @endif
        @endif
    </section>

    {{-- Проверка файлом --}}
    <section class="card" id="files">
        <h2>Проверка файлом</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            Файл .txt, .csv или .gz — один адрес в строке (из .csv берётся первый столбец). Любой объём: проверка начинается сразу,
            пока файл загружается. В результат попадают только адреса с балансом. Если связь оборвётся — выберите тот же файл ещё раз, загрузка продолжится.
            Сам файл удаляется сразу после проверки, хранится только результат.
        </p>
        <div class="row" style="align-items:center;flex-wrap:wrap">
            <input type="file" id="jobFile" accept=".txt,.csv,.tsv,.gz,text/plain,text/csv,application/gzip" @disabled(! $usable)
                   style="flex:1;min-width:0;padding:10px;font:14px system-ui">
            <button type="button" id="jobStart" @disabled(! $usable)>Проверить файл</button>
        </div>
        <div id="jobMsg" class="notice bad" style="display:none"></div>

        <template id="jobTpl">
            <div class="job jobcard" data-status="processing" style="margin-top:12px">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
                    <b style="font-size:15px"></b><span class="muted job-state">Идёт проверка…</span>
                </div>
                <div class="bar" style="height:6px;background:var(--border);border-radius:3px;margin:10px 0;overflow:hidden">
                    <div class="bar-up" style="height:100%;background:var(--accent);width:0%"></div>
                </div>
                <div class="muted" style="font-size:13px">
                    Загружено <span class="j-up">0</span> из <span class="j-size"></span> МБ ·
                    проверено <b class="j-lines">0</b> · валидных <span class="j-valid">0</span> ·
                    с балансом <b class="j-found">0</b> · <span class="j-btc">0</span> BTC · <span class="j-eth">0</span> ETH
                </div>
            </div>
        </template>
        <div id="jobList">
        @foreach ($jobs as $job)
            @php($st = $job->toStatus())
            <div class="job jobcard" data-id="{{ $job->id }}" data-status="{{ $job->status }}" style="margin-top:12px">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
                    <b style="font-size:15px">{{ $job->filename }}</b>@if ($job->groups) <span class="muted" style="font-size:13px">· групп: {{ number_format($job->groups, 0, '.', ' ') }}</span>@endif
                    <span class="muted job-state">
                        @switch($job->status)
                            @case('done') Готово · {{ LocalTime::format($job->finished_at) }} @break
                            @case('failed') Ошибка: {{ $job->error }} @break
                            @case('expired') Результат удалён (хранится {{ \App\Models\CheckJob::KEEP_DAYS }} дней) @break
                            @default Идёт проверка…
                        @endswitch
                    </span>
                </div>
                <div class="bar" style="height:6px;background:var(--border);border-radius:3px;margin:10px 0;overflow:hidden">
                    <div class="bar-up" style="height:100%;background:var(--accent);width:{{ $job->size ? round(100 * $job->uploaded / $job->size, 1) : 0 }}%"></div>
                </div>
                <div class="muted" style="font-size:13px">
                    Загружено <span class="j-up">{{ number_format($job->uploaded / 1048576, 1, '.', ' ') }}</span> из <span class="j-size">{{ number_format($job->size / 1048576, 1, '.', ' ') }}</span> МБ ·
                    проверено <b class="j-lines">{{ number_format($job->lines, 0, '.', ' ') }}</b> ·
                    валидных <span class="j-valid">{{ number_format($job->valid, 0, '.', ' ') }}</span> ·
                    с балансом <b class="j-found">{{ number_format($job->found, 0, '.', ' ') }}</b> ·
                    <span class="j-btc">{{ $st['btc'] }}</span> BTC · <span class="j-eth">{{ $st['eth'] }}</span> ETH
                </div>
                @if ($job->status === 'done')
                    @if ($job->found > 0)
                        <div class="row" style="margin-top:10px">
                            <a href="{{ route('cabinet.jobs.download', $job->id) }}"><button type="button">Скачать адреса с балансом (.csv.gz)</button></a>
                        </div>
                        @php($preview = \App\Http\Controllers\Cabinet\JobController::preview($job))
                        <div class="scroll">
                            <table class="tbl">
                                <thead><tr><th>Адрес</th><th>Сеть</th><th style="text-align:right">Баланс</th></tr></thead>
                                <tbody>
                                @foreach ($preview as $row)
                                    <tr><td class="mono">{{ $row[0] }}</td><td>{{ $row[1] === 'ethereum' ? 'ETH' : 'BTC' }}</td><td class="num">{{ $row[3] }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($job->found > count($preview))
                            <p class="muted" style="font-size:13px;margin:8px 0 0">Показаны первые {{ count($preview) }} из {{ number_format($job->found, 0, '.', ' ') }} — остальные в файле.</p>
                        @endif
                    @else
                        <p class="muted" style="font-size:13px;margin:10px 0 0">Адресов с балансом не найдено.</p>
                    @endif
                @endif
            </div>
        @endforeach
        </div>
    </section>

    <script>
    (() => {
        const csrf = @json(csrf_token());
        const urls = { store: @json(route('cabinet.jobs.store')), base: @json(url('/cabinet/jobs')) };
        const $ = (s, el = document) => el.querySelector(s);
        const fmt = n => Number(n).toLocaleString('ru-RU');
        const mb = n => (n / 1048576).toLocaleString('ru-RU', { maximumFractionDigits: 1 });
        const msg = t => { const m = $('#jobMsg'); m.textContent = t || ''; m.style.display = t ? '' : 'none'; };
        const sleep = ms => new Promise(r => setTimeout(r, ms));
        const fileKey = f => `wc-job:${f.name}:${f.size}:${f.lastModified}`;
        const store = { get: k => { try { return localStorage.getItem(k); } catch { return null; } },
                        set: (k, v) => { try { localStorage.setItem(k, v); } catch {} } };

        async function api(url, opts = {}) {
            const r = await fetch(url, { credentials: 'same-origin', ...opts,
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', ...(opts.headers || {}) } });
            let body = {}; try { body = await r.json(); } catch {}
            return { status: r.status, body };
        }

        let uploading = false;
        async function upload(file) {
            if (uploading) { msg('Дождитесь окончания текущей загрузки.'); return; }
            uploading = true;
            try { await doUpload(file); } finally { uploading = false; }
        }

        async function doUpload(file) {
            msg('');
            let id = store.get(fileKey(file)), uploaded = 0;
            if (id) { // тот же файл уже начинали — продолжаем
                const s = await api(`${urls.base}/${id}`);
                if (s.status === 200 && (s.body.status === 'uploading' || s.body.status === 'processing') && s.body.uploaded < s.body.size) {
                    uploaded = s.body.uploaded;
                } else { id = null; }
            }
            if (!id) {
                const r = await api(urls.store, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ filename: file.name, size: file.size }) });
                if (r.status !== 201) { msg(r.body.message || Object.values(r.body.errors || {}).flat()[0] || 'Не удалось начать загрузку.'); return; }
                id = String(r.body.id);
                store.set(fileKey(file), id);
            }
            let card = $(`.job[data-id="${id}"]`);
            if (!card) { // новая карточка задания — без перезагрузки, чтобы не потерять выбранный файл
                card = $('#jobTpl').content.firstElementChild.cloneNode(true);
                card.dataset.id = id;
                $('b', card).textContent = file.name;
                $('.j-size', card).textContent = mb(file.size);
                $('#jobList').prepend(card);
            }
            card.dataset.status = 'processing';
            const chunk = 8 * 1024 * 1024;
            let fails = 0;
            while (uploaded < file.size) {
                const part = file.slice(uploaded, Math.min(uploaded + chunk, file.size));
                try {
                    const r = await api(`${urls.base}/${id}/chunk?offset=${uploaded}`, { method: 'PUT',
                        headers: { 'Content-Type': 'application/octet-stream' }, body: part });
                    if (r.status === 200 || r.status === 409) {
                        if (typeof r.body.uploaded !== 'number') { msg(r.body.message || 'Загрузка остановлена.'); return; }
                        uploaded = r.body.uploaded; fails = 0;
                        $('.bar-up', card).style.width = (100 * uploaded / file.size).toFixed(1) + '%';
                        $('.j-up', card).textContent = mb(uploaded);
                        continue;
                    }
                    msg(r.body.message || `Ошибка загрузки (${r.status}).`);
                    if (r.status < 500 && r.status !== 429) return;
                } catch { /* обрыв сети — повторим */ }
                fails++;
                msg(`Связь прервалась, повтор через ${Math.min(30, 2 * fails)} с… (загружено ${mb(uploaded)} МБ)`);
                await sleep(Math.min(30, 2 * fails) * 1000);
            }
            msg('');
        }

        $('#jobStart')?.addEventListener('click', () => {
            const f = $('#jobFile').files[0];
            if (!f) { msg('Выберите файл.'); return; }
            if (!/\.(txt|csv|tsv|gz)$/i.test(f.name)) { msg('Подойдёт файл .txt, .csv или .gz.'); return; }
            upload(f);
        });

        // Обновляем карточки идущих заданий.
        async function poll() {
            const active = [...document.querySelectorAll('.job')].filter(j => ['uploading', 'processing'].includes(j.dataset.status));
            for (const card of active) {
                const r = await api(`${urls.base}/${card.dataset.id}`);
                if (r.status !== 200) continue;
                const s = r.body;
                $('.j-lines', card).textContent = fmt(s.lines);
                $('.j-valid', card).textContent = fmt(s.valid);
                $('.j-found', card).textContent = fmt(s.found);
                $('.j-btc', card).textContent = s.btc;
                $('.j-eth', card).textContent = s.eth;
                $('.j-up', card).textContent = mb(s.uploaded);
                $('.bar-up', card).style.width = (100 * s.uploaded / s.size).toFixed(1) + '%';
                card.dataset.status = s.status;
                if (['done', 'failed', 'expired'].includes(s.status)) {
                    // Готово — перерисуем страницу с итогами, но не посреди загрузки другого файла.
                    if (!uploading) { location.hash = 'files'; location.reload(); return; }
                    $('.job-state', card).textContent = s.status === 'done' ? 'Готово' : 'Ошибка: ' + (s.error || '');
                }
            }
            setTimeout(poll, 2000);
        }
        poll();
    })();
    </script>

    {{-- Проверенные кошельки --}}
    @if ($recent->isNotEmpty())
        <section class="card">
            <h2>Ваши кошельки</h2>
            <p class="muted" style="margin:0;font-size:14px">Последние проверенные адреса и их баланс.</p>
            <div class="scroll">
                <table class="tbl">
                    <thead><tr><th>Адрес</th><th>Сеть</th><th style="text-align:right">Баланс</th><th>Проверок</th><th>Последняя</th></tr></thead>
                    <tbody>
                    @foreach ($recent as $w)
                        <tr>
                            <td class="mono">{{ $w->address }}</td>
                            <td>{{ $w->network === 'ethereum' ? 'ETH' : 'BTC' }}</td>
                            <td class="num">{{ CheckedWallet::formatBalance($w->network, $w->balance) }}</td>
                            <td class="num">{{ $w->checks }}</td>
                            <td>{{ LocalTime::format($w->last_checked_at) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- API --}}
    <section class="card">
        <h2>API</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            Те же проверки из вашей программы — без ограничений, пока доступ действует.
            Ключ передаётся заголовком <code>X-API-Key</code>.
        </p>
        @if (session('new_api_key'))
            <div class="notice">Новый ключ — скопируйте сейчас, повторно его не показать. Прежний ключ перестал работать.</div>
            <div class="secret">{{ session('new_api_key') }}</div>
            <div class="secret" style="margin-top:8px">curl -H "X-API-Key: {{ session('new_api_key') }}" {{ url('/api/v1/check') }}/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo</div>
        @else
            <p style="margin:0 0 12px;font-size:14px">Текущий ключ: <code>{{ $client->key_prefix }}…</code></p>
        @endif
        <form method="post" action="{{ route('cabinet.key') }}" style="margin-top:12px"
              onsubmit="return confirm('Выпустить новый ключ? Прежний перестанет работать в течение нескольких секунд.')">
            @csrf
            <button type="submit" class="secondary" @disabled(! $usable)>Выпустить новый ключ</button>
        </form>
        <p class="muted" style="font-size:13px;margin:14px 0 0">
            <code>GET {{ url('/api/v1/check') }}/&lt;адрес&gt;</code> ·
            <code>POST {{ url('/api/v1/check/batch') }}</code> <code>{"addresses": [...]}</code> — до 1000 адресов за запрос ·
            <code>POST {{ url('/api/v1/batches') }}</code> — отправить список и забрать результат позже ·
            <code>{{ url('/api/v1/jobs') }}</code> — проверка файлом.
            <br><a href="{{ route('docs') }}" style="color:inherit">Документация и готовые скрипты →</a>
        </p>
    </section>
@endsection
