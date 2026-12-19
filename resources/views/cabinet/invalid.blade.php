@extends('layouts.site')

@section('title', __('This link is no longer valid'))
@section('head')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <h1>{{ __('This link is no longer valid') }}</h1>
    <p class="lead">{{ __('It may have been replaced by a new one. Ask for an up-to-date invitation link.') }}</p>
    <p><a href="{{ route('home') }}" style="color:var(--accent)">{{ __('Check a single address →') }}</a></p>
@endsection
