@extends('layouts.site')

@section('content')
    <h1>Проверка кошелька</h1>
    <p class="lead">Bitcoin или Ethereum — введите адрес, проверим формат и покажем баланс.</p>

    <form class="inline" method="get" action="{{ route('home') }}">
        <input type="text" name="address" value="{{ $address }}" placeholder="bc1q… / 1… / 3… / 0x…"
               autocomplete="off" spellcheck="false" autofocus required maxlength="120">
        <button type="submit">Проверить</button>
    </form>

    @if ($error)
        <section class="card"><span class="badge bad">{{ $error }}</span></section>
    @elseif ($result)
        @php($eth = ($result['network'] ?? null) === 'ethereum')
        <section class="card">
            @if ($result['valid'])
                <span class="badge ok">Адрес валиден · {{ $eth ? 'Ethereum' : 'Bitcoin' }}</span>
                <div class="addr">{{ $result['address'] }}</div>
                <div class="balance">{{ $eth ? $result['balance_eth'] : $result['balance_btc'] }} <small>{{ $eth ? 'ETH' : 'BTC' }}</small></div>
                <dl>
                    @unless ($eth)
                        <dt>Тип</dt><dd>{{ strtoupper($result['type']) }}</dd>
                    @endunless
                    <dt>{{ $eth ? 'Wei' : 'Сатоши' }}</dt><dd>{{ $eth ? $result['balance'] : number_format($result['balance'], 0, '.', ' ') }}</dd>
                    <dt>В базе</dt><dd>{{ $result['found'] ? 'да' : 'нет (баланс 0)' }}</dd>
                    @if ($result['as_of'])
                        <dt>Данные на</dt><dd>{{ \App\Support\LocalTime::format($result['as_of']) }}</dd>
                    @endif
                </dl>
            @else
                <span class="badge bad">Невалидный адрес</span>
                <div class="addr">{{ $result['address'] }}</div>
                <p style="margin:0;color:var(--muted)">Это не похоже на адрес Bitcoin или Ethereum: неверный формат или контрольная сумма.</p>
            @endif
        </section>
    @endif

    <div class="api">
        API: <code>GET {{ url('/api/v1/check') }}/&lt;адрес&gt;</code><br>
        Без ключа — ограниченное число запросов в минуту. Безлимитный доступ — по ключу в заголовке <code>X-API-Key</code>.<br>
        <a href="{{ route('docs') }}" style="color:inherit">Документация API</a> — один адрес, пакет до 1000, проверка файлом.
    </div>
@endsection
