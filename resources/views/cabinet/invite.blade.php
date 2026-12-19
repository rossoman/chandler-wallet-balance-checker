@extends('layouts.site')

@php($trial = $key->trial_days && ! $key->activated_at ? (int) $key->trial_days : null)

@section('title', __('Your Wallet Checker invitation'))
@section('og_title', __('Your Wallet Checker invitation'))
@section('og_description', __('Your dashboard: batch balance checks for Bitcoin and Ethereum, plus an unlimited API.').($trial ? ' '.trans_choice(':count day free.|:count days free.', $trial) : ''))
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <h1>{{ __('Your Wallet Checker invitation') }}</h1>
    <p class="lead">
        @if ($trial)
            {{ trans_choice('Your :count-day trial starts the first time you sign in.', $trial) }}
        @else
            {{ __('Sign in to your dashboard.') }}
        @endif
    </p>

    <form id="enter" method="post" action="{{ route('invite.enter', $token) }}">
        @csrf
        <button type="submit">{{ __('Open dashboard') }}</button>
    </form>
    <p class="muted" style="font-size:14px;margin-top:14px">{{ __('Save this link — it’s how you sign in to your dashboard.') }}</p>

    {{-- Человек попадает в кабинет сразу; роботы превью скрипты не выполняют и пробный период не запускают. --}}
    <script>document.getElementById('enter').submit();</script>
@endsection
