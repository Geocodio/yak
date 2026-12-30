<x-layouts::auth.simple :title="__('Sign In')">
    <div class="stage" id="yak-stage">
        <video id="yak-video" muted playsinline preload="auto" poster="{{ asset('videos/yak-sunglasses-poster.jpg') }}" src="{{ asset('videos/yak-sunglasses.mp4') }}"></video>
    </div>

    <h1 class="title">Y<span class="a">a</span>k.</h1>
    <p class="eyebrow">Your team's coding agent</p>

    <a href="{{ route('auth.google') }}" data-testid="google-signin" class="btn">
        <svg viewBox="0 0 24 24" fill="#fff" aria-hidden="true">
            <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.1z"/>
            <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
            <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"/>
            <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>
        </svg>
        <span>Continue with Google</span>
    </a>

    @if ($errors->any())
        <p class="error">{{ $errors->first() }}</p>
    @endif

    <a href="https://geocodio.github.io/yak/" target="_blank" rel="noopener" data-testid="how-yak-works" class="how">New here? See how Yak works</a>

    <script>
        (function () {
            const video = document.getElementById('yak-video');
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                return;
            }
            function play() {
                if (video.paused) {
                    video.currentTime = 0;
                    video.play().catch(function () {});
                }
            }
            video.play().catch(function () {});
            document.getElementById('yak-stage').addEventListener('mouseenter', play);
        })();
    </script>
</x-layouts::auth.simple>
