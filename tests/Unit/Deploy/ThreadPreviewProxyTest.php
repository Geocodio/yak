<?php

/**
 * Removes every line block the install setting adds and the inline download suffix.
 */
function withoutAppNotes(string $template): string
{
    $template = preg_replace('/^\{% if yak_thread_app_notes \| default\(false\) %\}\n.*?^\{% endif %\}\n/ms', '', $template);

    return str_replace("{{ '&p=github.com%2Fcaddyserver%2Freplace-response' if yak_thread_app_notes | default(false) else '' }}", '', $template);
}

dataset('proxy templates', [
    'snippet' => ['ansible/roles/ssl/templates/thread-preview.caddy.j2', 'thread-preview.caddy.j2'],
    'caddyfile' => ['ansible/roles/ssl/templates/Caddyfile.j2', 'Caddyfile.j2'],
    'env' => ['ansible/roles/yak-container/templates/env.j2', 'env.j2'],
    'ssl tasks' => ['ansible/roles/ssl/tasks/main.yml', 'ssl-tasks-main.yml'],
]);

it('renders today\'s templates when the setting is off', function (string $path, string $fixture) {
    expect(withoutAppNotes(file_get_contents(dirname(__DIR__, 3) . '/' . $path)))
        ->toBe(file_get_contents(dirname(__DIR__, 2) . '/Fixtures/infra/app-notes-off/' . $fixture));
})->with('proxy templates');

it('puts every addition behind the setting', function (string $path) {
    $template = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    $opens = substr_count($template, '{% if yak_thread_app_notes');

    expect(preg_match_all('/^\{% if yak_thread_app_notes \| default\(false\) %\}\n/m', $template))->toBe($opens)
        ->and(withoutAppNotes($template))->not->toContain('yak_thread_app_notes')
        ->and($template)->not->toContain('{% else %}');
})->with([
    'ansible/roles/ssl/templates/thread-preview.caddy.j2',
    'ansible/roles/ssl/templates/Caddyfile.j2',
    'ansible/roles/yak-container/templates/env.j2',
]);

it('adds the replace plugin to the download only behind the setting', function () {
    $tasks = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/tasks/main.yml');

    expect($tasks)->toContain("&p=github.com%2Fcaddy-dns%2F{{ caddy_dns_provider }}{{ '&p=github.com%2Fcaddyserver%2Freplace-response' if yak_thread_app_notes | default(false) else '' }}\"");
});

beforeEach(function () {
    $this->snippet = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/thread-preview.caddy.j2');
    $this->caddyfile = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/Caddyfile.j2');
});

it('sets frame-ancestors to the dashboard only', function () {
    $proxy = strpos($this->snippet, 'reverse_proxy {http.request.header.X-Upstream-Host}');
    $add = strpos($this->snippet, 'header +Content-Security-Policy "frame-ancestors https://{{ yak_domain }}"');
    $block = substr($this->snippet, $proxy);

    // The strip stays inside reverse_proxy.
    expect($block)
        ->toContain('header_down -X-Frame-Options')
        ->toContain('header_down Content-Security-Policy "frame-ancestors [^;]*;?" ""');

    // Caddy runs header_down additions before replacements, so an add next to
    // the strip is stripped again.
    expect($this->snippet)->not->toContain('header_down +Content-Security-Policy');

    // The add is a deferred header directive written before the terminal
    // reverse_proxy, inside the route.
    expect($add)->not->toBeFalse()
        ->and($add)->toBeGreaterThan(strpos($this->snippet, 'route {'))
        ->and($add)->toBeLessThan($proxy)
        ->and(substr($this->snippet, $add, 150))->toContain('defer');
});

it('strips every Yak cookie before the sandbox', function () {
    expect($this->snippet)->toContain('header_up Cookie "(__Host-yak_preview|yak_share_session|__Host-yak-session|yak-session|XSRF-TOKEN)=');
});

it('clears client X-Upstream headers before forward_auth', function () {
    $clear = strpos($this->snippet, 'request_header -X-Upstream-Host');

    expect($clear)->not->toBeFalse()
        ->and($clear)->toBeLessThan(strpos($this->snippet, 'forward_auth'))
        ->and($this->snippet)->toContain('request_header -X-Upstream-Port', 'request_header -X-Yak-Thread-Id');
});

it('routes the handshake and the status poll to the thread endpoints', function () {
    expect($this->snippet)
        ->toContain('handle /_yak/auth')
        ->toContain('rewrite * /internal/deployments/preview-auth')
        ->toContain('handle /_yak/preview-status')
        ->toContain('rewrite * /internal/threads/preview/status')
        ->toContain('uri /internal/threads/preview/wake');
});

it('is included before the generic preview handler', function () {
    $include = strpos($this->caddyfile, "{% include 'thread-preview.caddy.j2' %}");

    expect($include)->not->toBeFalse()
        ->and($include)->toBeLessThan(strpos($this->caddyfile, '@preview host'))
        ->and(substr_count($this->caddyfile, 'thread-preview'))->toBe(1);
});

it('adds the notes script only to HTML pages that are not downloads', function () {
    $replace = strpos($this->snippet, 'replace stream');

    expect($this->snippet)
        ->toContain('header Content-Type text/html*')
        ->toContain('header !Content-Disposition')
        ->toContain('"</head>" "<script src=\\"/_yak/notes.js?v=2\\" nonce=\\"yaknotes\\" data-yak-parent=\\"https://{{ yak_domain }}\\"></script></head>"')
        ->and($replace)->toBeGreaterThan(strpos($this->snippet, 'forward_auth'))
        ->and($replace)->toBeLessThan(strpos($this->snippet, 'reverse_proxy {http.request'));
});

it('asks the upstream for identity and compresses itself', function () {
    $proxy = strpos($this->snippet, 'reverse_proxy {http.request');

    expect(strpos($this->snippet, 'header_up Accept-Encoding identity'))->toBeGreaterThan($proxy)
        ->and(strpos($this->snippet, 'encode zstd gzip'))->toBeLessThan(strpos($this->snippet, 'replace stream'));
});

it('serves the notes script from Yak', function () {
    $handle = strpos($this->snippet, 'handle /_yak/notes.js');

    expect($handle)->not->toBeFalse()
        ->and(substr($this->snippet, $handle, 200))->toContain('rewrite * /yak-notes.js', 'reverse_proxy localhost:8080')
        ->and(substr($this->snippet, $handle, 600))->toContain('header_down Cache-Control no-cache')
        ->and($handle)->toBeLessThan(strpos($this->snippet, "        handle {\n"));
});

it('clears a client policy header before forward_auth', function () {
    $clear = strpos($this->snippet, 'request_header -X-Yak-App-Notes-Policy');

    expect($clear)->not->toBeFalse()
        ->and($clear)->toBeLessThan(strpos($this->snippet, 'forward_auth'))
        ->and(strpos($this->snippet, 'header_up -X-Yak-App-Notes-Policy'))->toBeGreaterThan(strpos($this->snippet, 'reverse_proxy {http.request'));
});

it('rewrites script-src only for the policy matcher', function () {
    preg_match('/^\s*header @appNotesPolicy Content-Security-Policy .*\{$/m', $this->snippet, $header, PREG_OFFSET_CAPTURE);
    $meta = strpos($this->snippet, 'replace @appNotesPolicy');

    expect($this->snippet)->toContain('@appNotesPolicy header X-Yak-App-Notes-Policy rewrite')
        ->and($header)->not->toBeEmpty()
        ->and(substr($this->snippet, $header[0][1], 400))->toContain('defer')
        ->and($meta)->not->toBeFalse()
        ->and(substr($this->snippet, $meta, 500))->toContain('http-equiv');
});

it('keeps frame-ancestors after the notes lines', function () {
    $add = strpos($this->snippet, 'header +Content-Security-Policy "frame-ancestors https://{{ yak_domain }}"');

    expect(substr_count($this->snippet, 'header +Content-Security-Policy "frame-ancestors'))->toBe(1)
        ->and($add)->toBeGreaterThan(strpos($this->snippet, 'replace stream'))
        ->and($add)->toBeLessThan(strpos($this->snippet, 'reverse_proxy {http.request'));
});

it('orders replace after encode', function () {
    $order = strpos($this->caddyfile, 'order replace after encode');

    expect($order)->not->toBeFalse()
        ->and($order)->toBeLessThan(strpos($this->caddyfile, '{{ yak_domain }} {'))
        ->and(substr($this->caddyfile, 0, $order))->toContain('{% if yak_thread_app_notes | default(false) %}');
});

it('lets only the dashboard read preview responses, with its preview cookie', function () {
    $matcher = strpos($this->snippet, '@dashboardRead header Origin https://{{ yak_domain }}');
    $block = substr($this->snippet, strpos($this->snippet, 'header @dashboardRead {'), 200);

    expect($matcher)->not->toBeFalse()
        ->and($matcher)->toBeLessThan(strpos($this->snippet, 'reverse_proxy {http.request.header.X-Upstream-Host}'))
        ->and($block)->toContain('Access-Control-Allow-Origin https://{{ yak_domain }}', 'Access-Control-Allow-Credentials true', 'defer')
        ->and($this->snippet)->not->toContain('Access-Control-Allow-Origin *');
});

it('answers a page load with a page that retries when the app does not answer', function () {
    $errors = substr($this->snippet, strpos($this->snippet, 'handle_errors 502 503 504 {'));

    expect($errors)
        ->toContain('handle @threadPreview {')
        ->toContain('header X-Yak-Preview unreachable')
        ->toContain('@page header_regexp Sec-Fetch-Dest ^(document|iframe)$')
        ->toContain('frame-ancestors https://{{ yak_domain }}')
        ->toContain("parent.postMessage({ type: 'yak.preview.unreachable', on: on }, 'https://{{ yak_domain }}');");
});

it('keeps the directive after the included snippet on a line of its own', function () {
    // Ansible renders with trim_blocks and strips the last line break of an included file.
    expect($this->caddyfile)->toContain("{% include 'thread-preview.caddy.j2' %}\n\n    @preview host");
});
