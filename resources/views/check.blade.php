@extends('layouts.site')

@section('content')
    <h1>{{ __('Check a wallet') }}</h1>
    <p class="lead">{{ __('Enter a Bitcoin or Ethereum address to validate it and see its balance.') }}</p>

    @if (session('cabinet_error'))
        <div class="notice bad" style="margin:0 0 16px">{{ session('cabinet_error') }}</div>
    @endif

    <form class="inline" method="get" action="{{ route('home') }}">
        <input type="text" name="address" value="{{ $address }}" placeholder="bc1q… / 1… / 3… / 0x…"
               autocomplete="off" spellcheck="false" autofocus required maxlength="120">
        <button type="submit">{{ __('Check') }}</button>
    </form>

    @if ($error)
        <section class="card"><span class="badge bad">{{ $error }}</span></section>
    @elseif ($result)
        @php($eth = ($result['network'] ?? null) === 'ethereum')
        <section class="card">
            @if ($result['valid'])
                <span class="badge ok">{{ __('Valid address') }} · {{ $eth ? 'Ethereum' : 'Bitcoin' }}</span>
                <div class="addr">{{ $result['address'] }}</div>
                <div class="balance">{{ $eth ? $result['balance_eth'] : $result['balance_btc'] }} <small>{{ $eth ? 'ETH' : 'BTC' }}</small></div>
                <dl>
                    @unless ($eth)
                        <dt>{{ __('Type') }}</dt><dd>{{ strtoupper($result['type']) }}</dd>
                    @endunless
                    <dt>{{ $eth ? 'Wei' : __('Satoshi') }}</dt><dd>{{ $eth ? $result['balance'] : \App\Support\Num::format($result['balance']) }}</dd>
                    <dt>{{ __('In database') }}</dt><dd>{{ $result['found'] ? __('yes') : __('no (balance is 0)') }}</dd>
                    @if ($result['as_of'])
                        <dt>{{ __('Data as of') }}</dt><dd>{{ \App\Support\LocalTime::dateTime($result['as_of']) }}</dd>
                    @endif
                </dl>
            @else
                <span class="badge bad">{{ __('Invalid address') }}</span>
                <div class="addr">{{ $result['address'] }}</div>
                <p style="margin:0;color:var(--muted)">{{ __('This doesn’t look like a Bitcoin or Ethereum address: the format or checksum is wrong.') }}</p>
            @endif
        </section>
    @endif

    <div class="api">
        API: <code>GET {{ url('/api/v1/check') }}/&lt;{{ __('address') }}&gt;</code><br>
        {!! __('Without a key, requests are rate-limited per minute. For unlimited access, send your key in the <code>X-API-Key</code> header.') !!}<br>
        <a href="{{ route('docs') }}" style="color:inherit">{{ __('API documentation') }}</a> — {{ __('single address, batches of up to 1,000, file checks.') }}
    </div>
@endsection
