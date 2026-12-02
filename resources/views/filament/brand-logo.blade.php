@php
    $today = now('America/Araguaina')->toDateString();
@endphp

<span style="position: relative; display: inline-block; height: 100%; vertical-align: top;">
    <img
        src="{{ asset('images/logo.png') }}"
        alt="{{ __('filament-panels::layout.logo.alt', ['name' => filament()->getBrandName()]) }}"
        style="display: block; height: 100%; width: auto; max-width: none;"
    >

    @if ($today >= '2026-12-02' && $today <= '2027-01-05')
        <span aria-hidden="true" style="position: absolute; top: -14%; left: -16%; width: 119%; height: 58%; pointer-events: none; filter: drop-shadow(0 1px 1px #0005);">
            <span style="position: absolute; inset: 0; background: radial-gradient(ellipse at 53% 18%, #ff6c66, #de1e2b 38%, #890916 76%); clip-path: polygon(12% 85%, 13% 65%, 17% 48%, 24% 33%, 33% 20%, 43% 10%, 53% 3%, 62% 1%, 70% 4%, 78% 11%, 86% 21%, 92% 34%, 95% 51%, 94% 66%, 68% 55%, 43% 65%, 25% 66%, 21% 76%, 20% 88%);"></span>
            <span style="position: absolute; top: 29%; left: 18%; width: 82%; height: 41%; transform: rotate(-15deg); background: linear-gradient(180deg, #fff, #fff 43%, #dedee3); clip-path: polygon(0 64%, 4% 38%, 13% 21%, 26% 10%, 43% 4%, 61% 2%, 78% 7%, 91% 18%, 97% 36%, 100% 61%, 99% 92%, 94% 96%, 83% 77%, 69% 65%, 52% 62%, 36% 68%, 22% 80%, 10% 96%, 3% 98%);"></span>
            <span style="position: absolute; bottom: 0; left: 4%; width: 21%; aspect-ratio: 1; background: radial-gradient(circle at 35% 29%, #fff 20%, #eeeef1 57%, #c9cad1); border-radius: 50%;"></span>
        </span>
    @endif
</span>
