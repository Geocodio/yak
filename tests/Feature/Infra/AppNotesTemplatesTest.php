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
    expect(withoutAppNotes(file_get_contents(base_path($path))))
        ->toBe(file_get_contents(base_path('tests/Fixtures/infra/app-notes-off/' . $fixture)));
})->with('proxy templates');

it('puts every addition behind the setting', function (string $path) {
    $template = file_get_contents(base_path($path));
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
    $tasks = file_get_contents(base_path('ansible/roles/ssl/tasks/main.yml'));

    expect($tasks)->toContain("&p=github.com%2Fcaddy-dns%2F{{ caddy_dns_provider }}{{ '&p=github.com%2Fcaddyserver%2Freplace-response' if yak_thread_app_notes | default(false) else '' }}\"");
});

it('reads the install setting from the environment and defaults it off', function () {
    expect(config('yak.threads.app_notes'))->toBeFalse()
        ->and(file_get_contents(base_path('ansible/group_vars/yak.yml')))->toContain('yak_thread_app_notes: false');
});
