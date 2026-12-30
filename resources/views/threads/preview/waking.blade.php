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
        {{-- The app's terrain wait, drawn on the server: the same rings and CSS, moving with CSS only. --}}
        <style>
            {!! file_get_contents(resource_path('css/terrain.css')) !!}
            .terrain-band { --accent-text: var(--yak-orange); width: 100%; margin: 4px 0 26px; text-align: left; }
            .terrain-labels ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 2px; font-size: 14px; }
            .terrain-labels li { color: color-mix(in srgb, var(--yak-slate) 55%, transparent); }
            .terrain-labels li.is-current { order: -1; font-size: 16px; font-weight: 500; color: var(--yak-slate); }
            .terrain-labels li:not(.is-current)::before { content: '\2713\00a0'; color: var(--yak-green); }
        </style>
        @php
            $steps = $outcome->steps === [] ? [$outcome->state === 'waiting_for_slot' ? 'Waiting for a free sandbox' : 'Waking the sandbox'] : $outcome->steps;
        @endphp
        <div class="terrain-band" data-testid="preview-terrain">
            <svg class="terrain-svg" width="1100" height="140" viewBox="0 0 1100 140" aria-hidden="true">
                <g class="terrain-settle">
                    <g class="terrain-breathe">
                        <g class="terrain-drift">
                            @foreach (\App\Support\TerrainRings::terrain() as $ring)
                                <path d="{{ $ring['d'] }}" stroke-width="{{ $ring['width'] }}" stroke-opacity="{{ $ring['opacity'] }}"/>
                            @endforeach
                        </g>
                        @foreach (\App\Support\TerrainRings::steps(count($steps)) as $ring)
                            <path class="terrain-step" d="{{ $ring }}" stroke-width="1.8"/>
                            <path class="terrain-wave" d="{{ $ring }}" stroke-width="1.4"/>
                        @endforeach
                        <circle class="terrain-dot" cx="{{ \App\Support\TerrainRings::CENTER }}" cy="{{ \App\Support\TerrainRings::CENTER }}" r="4"/>
                    </g>
                </g>
            </svg>
            <div class="terrain-labels">
                <ul data-testid="preview-steps">
                    @foreach ($steps as $step)
                        <li @class(['is-current' => $loop->last])>{{ $step }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
        <script>
            (function () {
                const startedAt = Date.now();
                const stepList = document.querySelector('[data-testid="preview-steps"]');
                const band = document.querySelector('[data-testid="preview-terrain"]');
                const pause = () => band && band.classList.toggle('is-paused', document.hidden);
                document.addEventListener('visibilitychange', pause);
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
