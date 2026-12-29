<x-preview-shell
    :title="($failed ?? false) ? 'Preview unavailable' : 'Waking preview'"
    :failed="$failed ?? false"
    :sleeping="!($failed ?? false)"
    :mascot="($failed ?? false) ? 'mascot-failed.png' : 'mascot-sleeping.png'"
    :auto-refresh="!($failed ?? false)"
>
    @if ($failed ?? false)
        <h1>This preview didn't come up</h1>
        <p>Yak tried to boot the sandbox for <span class="hostname">{{ $deployment->hostname }}</span> and hit a snag.</p>
        <div class="reason">{{ $reason }}</div>
        <a class="cta" href="{{ rtrim(config('app.url'), '/') . route('deployments.show', $deployment, false) }}">
            Open in Yak dashboard <span class="arrow">&rarr;</span>
        </a>
        <p class="tagline">Or ping whoever pushed this branch &mdash; they'll know what's up.</p>
    @else
        <h1>Waking up the preview</h1>
        <div class="hostchip" title="{{ $deployment->hostname }}">
            <span class="dot"></span>
            <span class="repo">{{ $deployment->repository->name }}</span>
            <span class="sep">/</span>
            <span class="branch">{{ $deployment->branch_name }}</span>
        </div>
        <div class="meter">
            <div class="track"><span></span></div>
            <div class="legend"><span>Usually under a minute</span><b id="elapsed" data-testid="elapsed">0:00</b></div>
        </div>
        <script>
            (function () {
                const startedAt = Date.now();
                const elapsed = document.getElementById('elapsed');
                setInterval(function () {
                    const seconds = Math.floor((Date.now() - startedAt) / 1000);
                    elapsed.textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
                }, 1000);
            })();
        </script>
        <script>
            // Quietly poll the same URL with HEAD requests. The wake
            // endpoint returns 425 while the sandbox is still warming;
            // any other status means Caddy is now proxying to the live
            // sandbox (or the wake itself failed). Either way, reload
            // so the user sees the real response instead of this shim.
            (function () {
                // One probe chain only: every path schedules the next tick,
                // so a hidden tab or a hung request never ends the polling.
                async function probe() {
                    if (document.hidden) {
                        setTimeout(probe, 1000);
                        return;
                    }
                    try {
                        const res = await fetch(window.location.pathname + window.location.search, {
                            method: 'HEAD',
                            cache: 'no-store',
                            credentials: 'include',
                            redirect: 'manual',
                            signal: AbortSignal.timeout(10000),
                        });
                        if (res.status !== 425) {
                            window.location.reload();
                            return;
                        }
                    } catch (_) {
                        // Network blip or timeout while the container's
                        // network stack settles. The next tick retries.
                    }
                    setTimeout(probe, 2000);
                }
                setTimeout(probe, 2000);
            })();
        </script>
    @endif
</x-preview-shell>
