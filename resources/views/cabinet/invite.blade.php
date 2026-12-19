@extends('layouts.site')

@section('title', 'Приглашение в Wallet Checker')
@section('og_title', 'Приглашение в Wallet Checker')
@section('og_description', 'Личный кабинет: пакетная проверка балансов Bitcoin и Ethereum, безлимитный API.'.($key->trial_days && ! $key->activated_at ? ' '.$key->trial_days.' дней бесплатно.' : ''))
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <h1>Приглашение в Wallet Checker</h1>
    <p class="lead">
        @if ($key->trial_days && ! $key->activated_at)
            Пробный доступ на {{ $key->trial_days }} дней начнётся с первого входа.
        @else
            Вход в ваш личный кабинет.
        @endif
    </p>

    <form id="enter" method="post" action="{{ route('invite.enter', $token) }}">
        @csrf
        <button type="submit">Открыть кабинет</button>
    </form>
    <p class="muted" style="font-size:14px;margin-top:14px">Сохраните эту ссылку — по ней вы входите в кабинет.</p>

    {{-- Человек попадает в кабинет сразу; роботы превью скрипты не выполняют и пробный период не запускают. --}}
    <script>document.getElementById('enter').submit();</script>
@endsection
