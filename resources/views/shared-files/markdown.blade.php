<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono&family=IBM+Plex+Sans:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
    <style>
        :root { color-scheme: light dark;
            --bg: #fbfaf8; --panel: #fff; --ink: #1d1f24; --soft: #4a4f5a; --faint: #858a94; --hair: #e7e4df; --tint: #f4f1ec;
            --accent: #b45c35; --accent-soft: rgba(180, 92, 53, .28); --code-bg: #f5f3ef; }
        @media (prefers-color-scheme: dark) { :root {
            --bg: #111215; --panel: #17181d; --ink: #e9eaee; --soft: #b5b9c3; --faint: #858a94; --hair: #2a2c33; --tint: #1d1f25;
            --accent: #e09a7b; --accent-soft: rgba(224, 154, 123, .35); --code-bg: #1c1e24; } }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 16px/1.7 "IBM Plex Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; text-rendering: optimizeLegibility; }
        .doc { max-width: 44rem; margin: 0 auto; padding: 56px 32px 120px; overflow-wrap: break-word; }
        .doc > :first-child { margin-top: 0; }
        h1, h2, h3, h4, h5, h6 { font-weight: 600; color: var(--ink); letter-spacing: -.01em; scroll-margin-top: 24px; }
        h1 { font-size: 2.35rem; line-height: 1.15; margin: 2.4rem 0 .7rem; letter-spacing: -.02em; }
        .doc > h1:first-child + p { font-size: 1.15rem; color: var(--soft); margin-bottom: 2.2rem; }
        h2 { font-size: 1.55rem; line-height: 1.25; margin: 3rem 0 .9rem; padding-top: 1.6rem; border-top: 1px solid var(--hair); }
        .doc > h2:first-child { border-top: 0; padding-top: 0; }
        h3 { font-size: 1.2rem; line-height: 1.35; margin: 2.2rem 0 .6rem; }
        h4, h5, h6 { font-size: 1rem; margin: 1.8rem 0 .5rem; }
        h5, h6 { color: var(--soft); }
        p { margin: 0 0 1.1rem; }
        strong { font-weight: 600; color: var(--ink); }
        a { color: var(--accent); text-decoration: underline; text-decoration-color: var(--accent-soft); text-underline-offset: 3px; }
        a:hover { text-decoration-color: currentColor; }
        hr { border: 0; height: 1px; background: var(--hair); margin: 2.6rem 0; }
        code { font: .86em/1.5 "IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; background: var(--code-bg); border: 1px solid var(--hair); border-radius: 5px; padding: .08em .35em; }
        ul, ol { padding-left: 1.4rem; margin: 0 0 1.2rem; }
        li { margin: .35rem 0; padding-left: .2rem; }
        li > ul, li > ol { margin: .35rem 0 0; }
        li::marker { color: var(--faint); }
        ol > li::marker { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--accent); }
        li:has(> input[type="checkbox"]) { list-style: none; margin-left: -1.3rem; }
        li > input[type="checkbox"] { accent-color: var(--accent); margin: 0 .5rem 0 0; vertical-align: -1px; }
        blockquote { margin: 1.4rem 0; padding: .9rem 1.2rem; background: var(--tint); border-radius: 10px; color: var(--soft); }
        blockquote > :last-child { margin-bottom: 0; }
        table { display: block; width: max-content; max-width: 100%; overflow-x: auto; margin: 1.4rem 0 1.8rem; border: 1px solid var(--hair); border-radius: 10px; border-collapse: separate; border-spacing: 0; font-size: .88rem; line-height: 1.5; }
        th { text-align: left; font-weight: 600; font-size: .74rem; letter-spacing: .04em; text-transform: uppercase; color: var(--faint); background: var(--tint); padding: 10px 14px; border-bottom: 1px solid var(--hair); }
        td code { white-space: nowrap; }
        td { padding: 10px 14px; border-bottom: 1px solid var(--hair); vertical-align: top; min-width: 8rem; }
        tr:last-child td { border-bottom: 0; }
        tbody tr:hover td { background: var(--tint); }
        pre { margin: 1.4rem 0; padding: 16px 18px; background: var(--code-bg); border: 1px solid var(--hair); border-radius: 10px; overflow-x: auto; font: .84rem/1.65 "IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        pre code { background: none; border: 0; padding: 0; font-size: inherit; }
        pre.is-diagram { background: var(--panel); padding: 24px; text-align: center; white-space: normal; }
        pre.is-diagram > code { display: none; }
        pre.is-diagram svg { max-width: 100%; height: auto; pointer-events: none; }
        img { max-width: 100%; height: auto; border-radius: 8px; }
        .toc { position: fixed; top: 56px; left: max(16px, calc(50% - 22rem - 250px)); width: 200px; max-height: calc(100vh - 96px); overflow-y: auto; font-size: 12.5px; line-height: 1.45; }
        .toc b { display: block; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--faint); margin-bottom: 8px; font-weight: 600; }
        .toc a { display: block; color: var(--faint); text-decoration: none; padding: 4px 0 4px 11px; border-left: 1px solid var(--hair); }
        .toc a.is-sub { padding-left: 22px; }
        .toc a:hover { color: var(--soft); }
        .toc a.is-current { color: var(--ink); border-left-color: var(--ink); }
        @media (max-width: 1140px) { .toc { display: none; } }
        @media (max-width: 600px) { .doc { padding: 32px 20px 80px; } h1 { font-size: 1.9rem; } h2 { font-size: 1.35rem; } }
        @media print { .toc { display: none; } body { background: #fff; } }
    </style>
</head>
<body>
    <article class="doc">
        {!! $body !!}
    </article>
    <script>
        (function () {
            var headings = Array.prototype.slice.call(document.querySelectorAll('.doc h2, .doc h3'));
            var used = {};

            headings.forEach(function (heading) {
                var slug = (heading.textContent || '').toLowerCase().trim().replace(/[^\w\s-]/g, '').replace(/\s+/g, '-') || 'section';
                var id = slug;
                for (var n = 2; used[id] || document.getElementById(id); n++) { id = slug + '-' + n; }
                used[id] = true;
                heading.id = heading.id || id;
            });

            if (headings.length >= 3) {
                var nav = document.createElement('nav');
                nav.className = 'toc';
                nav.setAttribute('aria-label', 'On this page');
                nav.innerHTML = '<b>On this page</b>';
                var links = headings.map(function (heading) {
                    var link = document.createElement('a');
                    link.href = '#' + heading.id;
                    link.textContent = heading.textContent;
                    link.className = heading.tagName === 'H3' ? 'is-sub' : '';
                    nav.appendChild(link);
                    return link;
                });
                document.body.appendChild(nav);

                var mark = function () {
                    var current = 0;
                    headings.forEach(function (heading, index) {
                        if (heading.getBoundingClientRect().top < 120) { current = index; }
                    });
                    links.forEach(function (link, index) { link.classList.toggle('is-current', index === current); });
                };
                window.addEventListener('scroll', mark, { passive: true });
                mark();
            }
        })();
    </script>
    @if ($hasDiagrams)
        <script src="{{ route('shared-files.mermaid') }}"></script>
        <script>
            (function () {
                if (!window.mermaid) {
                    return;
                }
                var dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                window.mermaid.initialize({ startOnLoad: false, suppressErrorRendering: true, securityLevel: 'strict', theme: dark ? 'dark' : 'neutral', fontFamily: 'IBM Plex Sans, ui-sans-serif, system-ui, sans-serif' });
                document.querySelectorAll('pre > code.language-mermaid').forEach(function (code, index) {
                    var pre = code.parentElement;
                    window.mermaid.render('yak-diagram-' + index, code.textContent || '').then(function (result) {
                        var figure = document.createElement('div');
                        figure.innerHTML = result.svg;
                        pre.appendChild(figure);
                        pre.classList.add('is-diagram');
                    }).catch(function () {});
                });
            })();
        </script>
    @endif
</body>
</html>
