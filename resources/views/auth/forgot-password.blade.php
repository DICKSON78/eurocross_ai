@extends('auth.layout')

@section('title','Forgot password')
@section('eyebrow','Account recovery')
@section('heading','Forgot your password?')
@section('subtitle','Enter your account email and we will send you a link to choose a new password.')

@section('content')
<form method="POST" action="{{ route('password.email') }}" class="space-y-4">
    @csrf
    <div>
        <label for="email" class="mb-1.5 block text-sm font-semibold text-plum-900">Email address</label>
        <div class="relative">
            <i class="fa-solid fa-envelope absolute left-3.5 top-1/2 -translate-y-1/2 text-plum-900/30" aria-hidden="true"></i>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="you@company.com" class="portal-input !pl-11">
        </div>
    </div>
    <button type="submit" class="w-full rounded-xl bg-ec-primary px-5 py-2.5 text-sm font-bold uppercase tracking-wide text-white shadow-md transition hover:bg-ec-dark hover:shadow-lg">Email reset link</button>
</form>
@endsection

@section('footer')
Remembered it? <a href="{{ route('login') }}" class="font-semibold text-ec-primary hover:underline">Back to sign in</a>
@endsection
