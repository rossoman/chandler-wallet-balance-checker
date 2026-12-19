@extends('layouts.site')

@section('title', 'Ссылка недействительна')
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <h1>Ссылка недействительна</h1>
    <p class="lead">Возможно, её заменили на новую. Попросите актуальную ссылку-приглашение.</p>
    <p><a href="{{ route('home') }}" style="color:var(--accent)">Проверить один адрес →</a></p>
@endsection
