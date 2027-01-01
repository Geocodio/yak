@php
    $failed = in_array($outcome->state, ['failing', 'destroyed', 'no_manifest'], true);
@endphp
<x-preview-shell
    :title="$failed ? 'Preview unavailable' : 'Waking preview'"
    :failed="$failed"
    :sleeping="! $failed"
    :mascot="$failed ? 'mascot-failed.png' : 'mascot-sleeping.png'"
    :auto-refresh="! $failed"
>
    @if ($outcome->state === 'destroyed')
        <h1>This sandbox was removed</h1>
        <p>Open the thread in Yak to restore it, then reload this page.</p>
    @elseif ($failed)
        <h1>This preview didn't come up</h1>
        <div class="reason" data-testid="preview-error">{{ $outcome->state === 'no_manifest' ? 'This repository has no .yak/preview.yml, so Yak does not know how to start a dev server.' : \App\Support\SecretRedactor::redact((string) $outcome->error) }}</div>
        @if ($outcome->state === 'failing')
            <p>{{ ($isCopy ?? false) ? 'Go back to the review' : 'Open the thread' }} in Yak and choose Try again, or ask Yak to fix it.</p>
        @endif
    @else
        <h1>{{ $outcome->state === 'waiting_for_slot' ? 'Waiting for a free sandbox' : 'Waking up the preview' }}</h1>
        {{-- The land of the app, drawn on the server from the same numbers. It rises with CSS only. --}}
        @php
            $steps = $outcome->steps === [] ? [$outcome->state === 'waiting_for_slot' ? 'Waiting for a free sandbox' : 'Waking the sandbox'] : $outcome->steps;
            [$farRidge, $middleRidge, $nearRidge, $nearestRidge, $front] = \App\Support\LandRidges::paths();
            $strengths = [34, 39, 44, 49];
        @endphp
        <style>
            @foreach (\App\Support\LandRidges::palettes() as $time => $palette)
                .land{{ $time === 'day' ? '' : "[data-time={$time}]" }} {
                    @foreach ($palette['ridges'] as $index => $color)
                        --ridge-{{ $index }}: color-mix(in srgb, {{ $color }} {{ $strengths[$index] }}%, var(--yak-cream));
                        --mist-{{ $index }}: color-mix(in srgb, color-mix(in srgb, {{ $palette['sky'][2] }} {{ 62 - 10 * $index }}%, {{ $color }}) {{ $strengths[$index] }}%, var(--yak-cream));
                    @endforeach
                    --front: color-mix(in srgb, {{ $palette['front'] }} 38%, var(--yak-cream));
                }
            @endforeach
            .land { position: fixed; z-index: -1; left: 0; bottom: 0; width: 100%; height: min(42vh, 37vw); pointer-events: none; }
            .land-peak { transform: scaleY(0.05); transform-origin: 0 6px; opacity: 0; transition: transform 1s cubic-bezier(0.2, 1.3, 0.4, 1), opacity 0.5s ease-out; }
            .land-peak.is-raised { transform: none; opacity: 1; }
            .land-steps { text-shadow: 0 0 14px var(--yak-cream), 0 0 5px var(--yak-cream), 0 0 2px var(--yak-cream); }
            .land-steps ul { list-style: none; margin: 4px 0 26px; padding: 0; display: flex; flex-direction: column; align-items: center; gap: 2px; font-size: 14px; }
            .land-steps li { color: var(--yak-slate); }
            .land-steps li.is-current { order: -1; font-size: 16px; font-weight: 500; color: var(--yak-slate); }
            .land-steps li:not(.is-current)::before { content: '\2713\00a0'; color: var(--yak-green); }
            @media (prefers-reduced-motion: reduce) { .land-peak { transition: none; } }
        </style>
        <svg class="land" viewBox="{{ -\App\Support\LandRidges::WIDTH / 2 }} -250 {{ \App\Support\LandRidges::WIDTH }} {{ 250 + \App\Support\LandRidges::BOTTOM }}" preserveAspectRatio="xMidYMax slice" aria-hidden="true" data-testid="preview-land">
            <defs>
                @foreach ($strengths as $index => $strength)
                    <linearGradient id="ridge-{{ $index }}" gradientUnits="userSpaceOnUse" x1="0" x2="0" y1="{{ [-140, 10, 30, 50][$index] }}" y2="{{ [20, 48, 72, 98][$index] }}">
                        <stop offset="0" style="stop-color: var(--ridge-{{ $index }})"/>
                        <stop offset="1" style="stop-color: var(--mist-{{ $index }})"/>
                    </linearGradient>
                @endforeach
            </defs>
            <path d="{{ $farRidge }}" fill="url(#ridge-0)"/>
            @for ($step = 0; $step < \App\Support\LandRidges::peakCount(); $step++)
                <path class="{{ $step < count($steps) - 1 ? 'land-peak is-raised' : 'land-peak' }}" d="{{ \App\Support\LandRidges::peak($step) }}" fill="url(#ridge-0)"/>
            @endfor
            @foreach ([1 => $middleRidge, 2 => $nearRidge, 3 => $nearestRidge] as $index => $ridge)
                <path d="{{ $ridge }}" fill="url(#ridge-{{ $index }})"/>
            @endforeach
            <path d="{{ $front }}" style="fill: var(--front)"/>
        </svg>
        <div class="land-steps">
            <ul data-testid="preview-steps">
                @foreach ($steps as $step)
                    <li @class(['is-current' => $loop->last])>{{ $step }}</li>
                @endforeach
            </ul>
        </div>
        <script>
            (function () {
                const startedAt = Date.now();
                const stepList = document.querySelector('[data-testid="preview-steps"]');
                const land = document.querySelector('[data-testid="preview-land"]');
                const hours = @json(\App\Support\LandRidges::hours());
                land.dataset.time = Object.keys(hours).filter((time) => new Date().getHours() >= hours[time]).pop() ?? 'night';
                function next() {
                    setTimeout(probe, Date.now() - startedAt < 3000 ? 250 : 1000);
                }

                // One probe chain only: every path schedules the next tick,
                // so a hidden tab or a hung request never ends the polling.
                async function probe() {
                    if (document.hidden) {
                        next();
                        return;
                    }
                    try {
                        const res = await fetch('/_yak/preview-status', { cache: 'no-store', credentials: 'include', signal: AbortSignal.timeout(10000) });
                        if (!res.ok) return;
                        const status = await res.json();
                        if (status.state === 'ready' || status.state === 'failing') {
                            location.reload();
                            return;
                        }
                        if (stepList && status.steps && status.steps.length) {
                            stepList.replaceChildren(...status.steps.map((step, index) => {
                                const item = document.createElement('li');
                                item.textContent = step;
                                item.classList.toggle('is-current', index === status.steps.length - 1);
                                return item;
                            }));
                            land.querySelectorAll('.land-peak').forEach((peak, index) => peak.classList.toggle('is-raised', index < status.steps.length - 1));
                        }
                    } catch (_) {
                    } finally {
                        next();
                    }
                }

                setTimeout(probe, 250);
            })();
        </script>
    @endif
    <a class="cta" href="{{ config('app.url') }}">
        Open Yak dashboard <span class="arrow">&rarr;</span>
    </a>
</x-preview-shell>
