@extends('security.layout')
@section('title', 'Trusted devices')
@section('subtitle', 'Review and remove devices trusted for email verification.')
@section('container-class', 'max-w-2xl')
@section('content')
    <section class="space-y-4" aria-labelledby="trustedDevicesHeading">
        <div>
            <h2 id="trustedDevicesHeading" class="font-semibold">Your trusted devices</h2>
            <p class="mt-1 text-sm text-gray-600">A maximum of three devices can skip email verification for 30 days.</p>
        </div>
        @forelse($devices as $device)
            @php
                $deviceRevoked = $device->revoked_at !== null;
                $deviceExpired = $device->expires_at->lte(now());
            @endphp
            <article class="space-y-3 rounded-xl border border-gray-200 p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="text-sm font-semibold">Trusted {{ $device->trusted_at->format('M j, Y') }}</h3>
                    @if ($device->id === $currentDeviceId)
                        <span class="rounded-full bg-blue-50 px-2 py-1 text-xs text-blue-900">This device</span>
                    @endif
                    <span class="rounded-full bg-gray-100 px-2 py-1 text-xs text-gray-700">{{ $deviceRevoked ? 'Revoked' : ($deviceExpired ? 'Expired' : 'Active') }}</span>
                </div>
                <dl class="grid gap-2 text-xs text-gray-600 sm:grid-cols-2">
                    <div><dt>Last used</dt><dd class="mt-1 text-gray-900">{{ $device->last_activity_at->format('M j, Y H:i T') }}</dd></div>
                    <div><dt>Last verified</dt><dd class="mt-1 text-gray-900">{{ $device->last_verified_at->format('M j, Y H:i T') }}</dd></div>
                    <div><dt>Expires</dt><dd class="mt-1 text-gray-900">{{ $device->expires_at->format('M j, Y H:i T') }}</dd></div>
                </dl>
                @if (!$deviceRevoked)
                    <details>
                        <summary class="cursor-pointer text-sm font-medium text-red-900">Remove device</summary>
                        <form method="POST" action="{{ route('security.mfa.devices.revoke', $device->id) }}" class="mt-3 space-y-3">
                            @csrf
                            <label class="block text-sm">Password<input name="current_password" type="password" required autocomplete="current-password" class="mt-1 block w-full rounded-lg border border-gray-300 p-3"></label>
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" required class="mt-1 accent-red-900"><span>Confirm removal.</span></label>
                            <button type="submit" class="rounded-lg border border-red-900 px-4 py-2 text-sm font-semibold text-red-900">Remove device</button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600">No trusted devices found.</p>
        @endforelse
        <details>
            <summary class="cursor-pointer text-sm font-semibold text-red-900">Remove all devices</summary>
            <form method="POST" action="{{ route('security.mfa.devices.revoke-all') }}" class="mt-3 space-y-3">
                @csrf
                <label class="block text-sm">Password<input name="current_password" type="password" required autocomplete="current-password" class="mt-1 block w-full rounded-lg border border-gray-300 p-3"></label>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" required class="mt-1 accent-red-900"><span>Confirm removing all devices.</span></label>
                <button type="submit" class="rounded-lg border border-red-900 px-4 py-2 text-sm font-semibold text-red-900">Remove all</button>
            </form>
        </details>
    </section>
@endsection
