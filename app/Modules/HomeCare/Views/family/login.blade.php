@extends('home-care::family.layout')

@section('title', 'Family sign-in')

@section('content')
<h1>Family sign-in</h1>
<div class="muted">{{ $tenant->name }}. Enter your email and we will send you a sign-in link. No password needed.</div>
@isset($problem)<div class="bad">{{ $problem }}</div>@endisset
@if($errors->any())<div class="bad">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>@endif
@if($sent)
    <div class="ok">If that address is on file for a family contact, a sign-in link is on its way. It expires in 30 minutes.</div>
@else
    <form method="POST" action="{{ route('home-care.family.send', ['tenant' => $tenant->slug]) }}" class="card">
        @csrf
        <input class="hp" type="text" name="website" value="" tabindex="-1" autocomplete="off" aria-hidden="true">
        <label>Email<input name="email" type="email" value="{{ old('email') }}" required></label>
        <button type="submit" class="btn">Email me a link</button>
    </form>
@endif
@endsection
