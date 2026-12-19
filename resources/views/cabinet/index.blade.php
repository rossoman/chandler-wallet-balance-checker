@extends('layouts.site')

@section('title', __('Dashboard — Wallet Checker'))
@section('main_class', 'wide')
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@php
    use App\Models\CheckedWallet;
    use App\Support\Btc;
    use App\Support\Eth;
    use App\Support\LocalTime;
    use App\Support\Num;
    use App\Http\Controllers\Cabinet\CabinetController;

    $usable = $client->isUsable();
    $exp = $client->expires_at;
    $daysLeft = $exp ? max(0, (int) ceil(now()->diffInHours($exp, false) / 24)) : null;

    // Job progress line; the numbers sit in spans that the script below keeps updating.
    $jobLine = fn (string $up, string $size, string $lines, string $valid, string $found) => __(
        'Uploaded :up of :size MB · checked :lines · valid :valid · with a balance :found', [
            'up' => '<span class="j-up">'.e($up).'</span>', 'size' => '<span class="j-size">'.e($size).'</span>',
            'lines' => '<b class="j-lines">'.e($lines).'</b>', 'valid' => '<span class="j-valid">'.e($valid).'</span>',
            'found' => '<b class="j-found">'.e($found).'</b>',
        ]);

    $js = [
        'locale' => app()->getLocale() === 'ru' ? 'ru-RU' : 'en-US',
        'wait' => __('Wait for the current upload to finish.'),
        'startFailed' => __('Couldn’t start the upload.'),
        'stopped' => __('Upload stopped.'),
        'uploadError' => __('Upload error (:status).'),
        'retry' => __('Connection lost, retrying in :sec s… (:mb MB uploaded)'),
        'choose' => __('Choose a file.'),
        'fileType' => __('Use a .txt, .csv or .gz file.'),
        'done' => __('Done'),
        'error' => __('Error: :error'),
    ];
@endphp

@section('content')
    <div class="topbar">
        <div>
            <h1 style="margin:0">{{ __('Dashboard') }}</h1>
            <div class="muted">{{ $client->name }}</div>
        </div>
        <form method="post" action="{{ route('cabinet.logout') }}">
            @csrf
            <button type="submit" class="secondary">{{ __('Sign out') }}</button>
        </form>
    </div>

    {{-- Доступ --}}
    @if (! $usable)
        <div class="notice bad">
            @if (! $client->active)
                {{ __('Your access is disabled. Contact us to continue.') }}
            @else
                {{ $client->isTrial()
                    ? __('Your trial ended on :date. Contact us to extend your access.', ['date' => LocalTime::date($exp)])
                    : __('Your paid period ended on :date. Contact us to extend your access.', ['date' => LocalTime::date($exp)]) }}
            @endif
        </div>
    @elseif ($client->isTrial())
        <div class="notice">{{ __('Trial until :date — :days left. Unlimited checks.', ['date' => LocalTime::date($exp), 'days' => CabinetController::days($daysLeft)]) }}</div>
    @elseif ($exp)
        <div class="notice">{{ __('Paid through :date. Unlimited checks.', ['date' => LocalTime::date($exp)]) }}</div>
    @else
        <div class="notice">{{ __('Your access never expires. Unlimited checks.') }}</div>
    @endif

    <div class="stats">
        <div class="stat"><span>{{ __('Checked this month') }}</span><b>{{ Num::format($usedThisMonth) }}</b></div>
        <div class="stat"><span>{{ __('Your BTC wallets') }} · {{ Num::format($totals['bitcoin']['addresses']) }}</span><b>{{ Btc::short((int) $totals['bitcoin']['total']) }} BTC</b></div>
        <div class="stat"><span>{{ __('Your ETH wallets') }} · {{ Num::format($totals['ethereum']['addresses']) }}</span><b>{{ Eth::short($totals['ethereum']['total']) }} ETH</b></div>
    </div>

    {{-- Telegram --}}
    <section class="card" id="telegram">
        <h2>{{ __('Telegram notifications') }}</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            {{ __('The bot messages you when a file check or an API batch finishes and sends a .txt file with the addresses it found. It also warns you when your access is about to expire. You can connect several chats: yourself, teammates, a group.') }}
        </p>
        @if (session('telegram_error'))
            <div class="notice bad">{{ session('telegram_error') }}</div>
        @endif
        @foreach ($telegramChats as $chat)
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px">
                <b style="min-width:140px">{{ $chat->title ?? __('Chat :id', ['id' => $chat->chat_id]) }}</b>
                <form method="post" action="{{ route('cabinet.telegram.update', $chat->id) }}" style="margin:0">
                    @csrf @method('patch')
                    <select name="notify" onchange="this.form.submit()" aria-label="{{ __('When to notify') }}">
                        @foreach (\App\Models\TelegramChat::modes() as $mode => $label)
                            <option value="{{ $mode }}" @selected($chat->notify === $mode)>{{ $label }}</option>
                        @endforeach
                    </select>
                </form>
                <form method="post" action="{{ route('cabinet.telegram.destroy', $chat->id) }}" style="margin:0"
                      onsubmit="return confirm(@js(__('Turn off notifications in this chat?')))">
                    @csrf @method('delete')
                    <button type="submit" class="secondary">{{ __('Disconnect') }}</button>
                </form>
            </div>
        @endforeach
        @if ($telegramReady)
            <form method="post" action="{{ route('cabinet.telegram.link') }}" target="_blank" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
                @csrf
                <button type="submit" @class(['secondary' => $telegramChats->isNotEmpty()])>{{ $telegramChats->isEmpty() ? __('Connect Telegram') : __('Connect another chat') }}</button>
                <button type="submit" name="group" value="1" class="secondary">{{ __('Connect a group') }}</button>
            </form>
            <p class="muted" style="font-size:13px;margin:10px 0 0">
                {{ __('The bot will open — tap Start (for a group, choose the group). Then refresh this page and the chat will appear in the list.') }}
            </p>
        @else
            <p class="muted" style="font-size:14px;margin:0">{{ __('Coming soon.') }}</p>
        @endif
    </section>

    {{-- Пакетная проверка --}}
    <section class="card">
        <h2>{{ __('Batch check') }}</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            {{ __('Up to :max addresses at a time: one per line, or separated by spaces or commas. You can mix Bitcoin and Ethereum.', ['max' => Num::format($maxAddresses)]) }}
        </p>
        <form method="post" action="{{ route('cabinet.check') }}">
            @csrf
            <textarea name="addresses" spellcheck="false" placeholder="34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo&#10;bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2&#10;0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8" @disabled(! $usable)>{{ $input }}</textarea>
            <div class="row" style="margin-top:10px">
                <button type="submit" @disabled(! $usable)>{{ __('Check') }}</button>
                <button type="submit" name="format" value="csv" class="secondary" @disabled(! $usable)>{{ __('Download CSV') }}</button>
            </div>
        </form>

        @if ($error)
            <div class="notice bad">{{ $error }}</div>
        @endif

        @if ($results)
            <div class="stats">
                <div class="stat"><span>{{ __('Addresses') }}</span><b>{{ Num::format($summary['total']) }}</b></div>
                <div class="stat"><span>{{ __('Valid') }}</span><b>{{ Num::format($summary['valid']) }}</b></div>
                <div class="stat"><span>{{ __('Found with a balance') }}</span><b>{{ Num::format($summary['found']) }}</b></div>
                <div class="stat"><span>{{ __('Total BTC') }}</span><b>{{ Btc::short($summary['btc_sat']) }}</b></div>
                <div class="stat"><span>{{ __('Total ETH') }}</span><b>{{ Eth::short($summary['eth_wei']) }}</b></div>
            </div>
            <div class="scroll">
                <table class="tbl">
                    <thead><tr><th>{{ __('Address') }}</th><th>{{ __('Network') }}</th><th style="text-align:right">{{ __('Balance') }}</th><th>{{ __('In database') }}</th></tr></thead>
                    <tbody>
                    @foreach ($results as $r)
                        <tr>
                            <td class="mono">{{ $r['address'] }}</td>
                            @if ($r['valid'])
                                <td>{{ $r['network'] === 'ethereum' ? 'ETH' : 'BTC · '.strtoupper($r['type']) }}</td>
                                <td class="num">{{ $r['network'] === 'ethereum' ? $r['balance_eth'] : $r['balance_btc'] }}</td>
                                <td>{{ $r['found'] ? __('yes') : '—' }}</td>
                            @else
                                <td colspan="3"><span class="badge bad">{{ __('invalid') }}</span></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if ($results[0]['as_of'] ?? null)
                <p class="muted" style="font-size:13px;margin:10px 0 0">{{ __('Balances as of :date.', ['date' => LocalTime::date($results[0]['as_of'])]) }}</p>
            @endif
        @endif
    </section>

    {{-- Проверка файлом --}}
    <section class="card" id="files">
        <h2>{{ __('File check') }}</h2>
        <p class="muted" style="margin:0 0 12px;font-size:14px">
            {{ __('A .txt, .csv or .gz file with one address per line (for .csv, the first column is used). Any size: checking starts right away, while the file is still uploading. Only addresses with a balance end up in the result. If the connection drops, choose the same file again and the upload will resume. The file itself is deleted right after the check; only the result is kept.') }}
        </p>
        <div class="row" style="align-items:center;flex-wrap:wrap">
            <input type="file" id="jobFile" accept=".txt,.csv,.tsv,.gz,text/plain,text/csv,application/gzip" @disabled(! $usable)
                   style="flex:1;min-width:0;padding:10px;font:14px system-ui">
            <button type="button" id="jobStart" @disabled(! $usable)>{{ __('Check file') }}</button>
        </div>
        <div id="jobMsg" class="notice bad" style="display:none"></div>

        <template id="jobTpl">
            <div class="job jobcard" data-status="processing" style="margin-top:12px">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
                    <b style="font-size:15px"></b><span class="muted job-state">{{ __('Checking…') }}</span>
                </div>
                <div class="bar" style="height:6px;background:var(--border);border-radius:3px;margin:10px 0;overflow:hidden">
                    <div class="bar-up" style="height:100%;background:var(--accent);width:0%"></div>
                </div>
                <div class="muted" style="font-size:13px">
                    {!! $jobLine('0', '', '0', '0', '0') !!} · <span class="j-btc">0</span> BTC · <span class="j-eth">0</span> ETH
                </div>
            </div>
        </template>
        <div id="jobList">
        @foreach ($jobs as $job)
            @php($st = $job->toStatus())
            <div class="job jobcard" data-id="{{ $job->id }}" data-status="{{ $job->status }}" style="margin-top:12px">
                <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
                    <b style="font-size:15px">{{ $job->filename }}</b>@if ($job->groups) <span class="muted" style="font-size:13px">· {{ __('groups: :count', ['count' => Num::format($job->groups)]) }}</span>@endif
                    <span class="muted job-state">
                        @switch($job->status)
                            @case('done') {{ __('Done') }} · {{ LocalTime::dateTime($job->finished_at) }} @break
                            @case('failed') {{ __('Error: :error', ['error' => $job->error]) }} @break
                            @case('expired') {{ __('Result deleted (results are kept for :days)', ['days' => CabinetController::days(\App\Models\CheckJob::KEEP_DAYS)]) }} @break
                            @default {{ __('Checking…') }}
                        @endswitch
                    </span>
                </div>
                <div class="bar" style="height:6px;background:var(--border);border-radius:3px;margin:10px 0;overflow:hidden">
                    <div class="bar-up" style="height:100%;background:var(--accent);width:{{ $job->size ? round(100 * $job->uploaded / $job->size, 1) : 0 }}%"></div>
                </div>
                <div class="muted" style="font-size:13px">
                    {!! $jobLine(Num::format($job->uploaded / 1048576, 1), Num::format($job->size / 1048576, 1), Num::format($job->lines), Num::format($job->valid), Num::format($job->found)) !!} ·
                    <span class="j-btc">{{ $st['btc'] }}</span> BTC · <span class="j-eth">{{ $st['eth'] }}</span> ETH
                </div>
                @if ($job->status === 'done')
                    @if ($job->found > 0)
                        <div class="row" style="margin-top:10px">
                            <a href="{{ route('cabinet.jobs.download', $job->id) }}"><button type="button">{{ __('Download addresses with a balance (.csv.gz)') }}</button></a>
                        </div>
                        @php($preview = \App\Http\Controllers\Cabinet\JobController::preview($job))
                        <div class="scroll">
                            <table class="tbl">
                                <thead><tr><th>{{ __('Address') }}</th><th>{{ __('Network') }}</th><th style="text-align:right">{{ __('Balance') }}</th></tr></thead>
                                <tbody>
                                @foreach ($preview as $row)
                                    <tr><td class="mono">{{ $row[0] }}</td><td>{{ $row[1] === 'ethereum' ? 'ETH' : 'BTC' }}</td><td class="num">{{ $row[3] }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($job->found > count($preview))
                            <p class="muted" style="font-size:13px;margin:8px 0 0">{{ __('Showing the first :shown of :total — the rest are in the file.', ['shown' => count($preview), 'total' => Num::format($job->found)]) }}</p>
                        @endif
                    @else
                        <p class="muted" style="font-size:13px;margin:10px 0 0">{{ __('No addresses with a balance found.') }}</p>
                    @endif
                @endif
            </div>
        @endforeach
        </div>
    </section>

    <script>
    (() => {
        const csrf = @json(csrf_token());
        const t = {{ Illuminate\Support\Js::from($js) }};
        const urls = { store: @json(route('cabinet.jobs.store')), base: @json(url('/cabinet/jobs')) };
        const $ = (s, el = document) => el.querySelector(s);
        const fmt = n => Number(n).toLocaleString(t.locale);
        const mb = n => (n / 1048576).toLocaleString(t.locale, { maximumFractionDigits: 1 });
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
            if (uploading) { msg(t.wait); return; }
            uploading = true;
            try { await doUpload(file); } finally { uploading = false; }
        }

        async function doUpload(file) {
            msg('');
            let id = store.get(fileKey(file)), uploaded = 0;
            if (id) { // this file was started before — resume
                const s = await api(`${urls.base}/${id}`);
                if (s.status === 200 && (s.body.status === 'uploading' || s.body.status === 'processing') && s.body.uploaded < s.body.size) {
                    uploaded = s.body.uploaded;
                } else { id = null; }
            }
            if (!id) {
                const r = await api(urls.store, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ filename: file.name, size: file.size }) });
                if (r.status !== 201) { msg(r.body.message || Object.values(r.body.errors || {}).flat()[0] || t.startFailed); return; }
                id = String(r.body.id);
                store.set(fileKey(file), id);
            }
            let card = $(`.job[data-id="${id}"]`);
            if (!card) { // new job card, without a reload so the chosen file isn't lost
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
                        if (typeof r.body.uploaded !== 'number') { msg(r.body.message || t.stopped); return; }
                        uploaded = r.body.uploaded; fails = 0;
                        $('.bar-up', card).style.width = (100 * uploaded / file.size).toFixed(1) + '%';
                        $('.j-up', card).textContent = mb(uploaded);
                        continue;
                    }
                    msg(r.body.message || t.uploadError.replace(':status', r.status));
                    if (r.status < 500 && r.status !== 429) return;
                } catch { /* network dropped — retry */ }
                fails++;
                msg(t.retry.replace(':sec', Math.min(30, 2 * fails)).replace(':mb', mb(uploaded)));
                await sleep(Math.min(30, 2 * fails) * 1000);
            }
            msg('');
        }

        $('#jobStart')?.addEventListener('click', () => {
            const f = $('#jobFile').files[0];
            if (!f) { msg(t.choose); return; }
            if (!/\.(txt|csv|tsv|gz)$/i.test(f.name)) { msg(t.fileType); return; }
            upload(f);
        });

        // Refresh the cards of running jobs.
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
                    // Finished — reload the page with the totals, but not in the middle of another upload.
                    if (!uploading) { location.hash = 'files'; location.reload(); return; }
                    $('.job-state', card).textContent = s.status === 'done' ? t.done : t.error.replace(':error', s.error || '');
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
            <h2>{{ __('Your wallets') }}</h2>
            <p class="muted" style="margin:0;font-size:14px">{{ __('Recently checked addresses and their balances.') }}</p>
            <div class="scroll">
                <table class="tbl">
                    <thead><tr><th>{{ __('Address') }}</th><th>{{ __('Network') }}</th><th style="text-align:right">{{ __('Balance') }}</th><th>{{ __('Checks') }}</th><th>{{ __('Last checked') }}</th></tr></thead>
                    <tbody>
                    @foreach ($recent as $w)
                        <tr>
                            <td class="mono">{{ $w->address }}</td>
                            <td>{{ $w->network === 'ethereum' ? 'ETH' : 'BTC' }}</td>
                            <td class="num">{{ CheckedWallet::formatBalance($w->network, $w->balance) }}</td>
                            <td class="num">{{ Num::format($w->checks) }}</td>
                            <td>{{ LocalTime::dateTime($w->last_checked_at) }}</td>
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
            {!! __('Run the same checks from your own code — unlimited while your access is active. Send the key in the <code>X-API-Key</code> header.') !!}
        </p>
        @if (session('new_api_key'))
            <div class="notice">{{ __('Here’s your new key — copy it now, it won’t be shown again. The previous key no longer works.') }}</div>
            <div class="secret">{{ session('new_api_key') }}</div>
            <div class="secret" style="margin-top:8px">curl -H "X-API-Key: {{ session('new_api_key') }}" {{ url('/api/v1/check') }}/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo</div>
        @else
            <p style="margin:0 0 12px;font-size:14px">{{ __('Current key:') }} <code>{{ $client->key_prefix }}…</code></p>
        @endif
        <form method="post" action="{{ route('cabinet.key') }}" style="margin-top:12px"
              onsubmit="return confirm(@js(__('Issue a new key? The previous one will stop working within a few seconds.')))">
            @csrf
            <button type="submit" class="secondary" @disabled(! $usable)>{{ __('Issue a new key') }}</button>
        </form>
        <p class="muted" style="font-size:13px;margin:14px 0 0">
            <code>GET {{ url('/api/v1/check') }}/&lt;{{ __('address') }}&gt;</code> ·
            <code>POST {{ url('/api/v1/check/batch') }}</code> <code>{"addresses": [...]}</code> — {{ __('up to 1,000 addresses per request') }} ·
            <code>POST {{ url('/api/v1/batches') }}</code> — {{ __('submit a list and collect the result later') }} ·
            <code>{{ url('/api/v1/jobs') }}</code> — {{ __('file check') }}.
            <br><a href="{{ route('docs') }}" style="color:inherit">{{ __('Documentation and ready-made scripts →') }}</a>
        </p>
    </section>
@endsection
