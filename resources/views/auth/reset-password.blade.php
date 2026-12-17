@extends('auth.layout')

@section('title','Reset password')
@section('eyebrow','Account recovery')
@section('heading','Choose a new password')
@section('subtitle','Use at least 8 characters.')

@section('content')
<form method="POST" action="{{ route('password.update') }}" class="space-y-4">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <div>
        <label for="email" class="mb-1.5 block text-sm font-semibold text-plum-900">Email address</label>
        <div class="relative">
            <i class="fa-solid fa-envelope absolute left-3.5 top-1/2 -translate-y-1/2 text-plum-900/30" aria-hidden="true"></i>
            <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autocomplete="username" placeholder="you@company.com" class="portal-input !pl-11">
        </div>
    </div>
    <div>
        <label for="password" class="mb-1.5 block text-sm font-semibold text-plum-900">New password</label>
        <div class="relative"><i class="fa-solid fa-lock absolute left-3.5 top-1/2 -translate-y-1/2 text-plum-900/30" aria-hidden="true"></i><input id="password" name="password" type="password" required minlength="8" autofocus autocomplete="new-password" placeholder="At least 8 characters" class="portal-input !pl-11"></div>
    </div>
    <div>
        <label for="password_confirmation" class="mb-1.5 block text-sm font-semibold text-plum-900">Confirm new password</label>
        <div class="relative"><i class="fa-solid fa-lock absolute left-3.5 top-1/2 -translate-y-1/2 text-plum-900/30" aria-hidden="true"></i><input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" placeholder="••••••••" class="portal-input !pl-11"></div>
    </div>
    <button type="submit" class="w-full rounded-xl bg-ec-primary px-5 py-2.5 text-sm font-bold uppercase tracking-wide text-white shadow-md transition hover:bg-ec-dark hover:shadow-lg">Reset password</button>
</form>
@endsection

@section('footer')
<a href="{{ route('login') }}" class="font-semibold text-ec-primary hover:underline">Back to sign in</a>
@endsection
