<?php

namespace Tests\Support;

/**
 * Renders in a play without running a module on the host: one `template` or `copy` costs 0.3 s of processor time,
 * a `debug` next to none. The text comes back in the output of the play.
 */
final class AnsibleRender
{
    /**
     * @return array<string, mixed> a task that prints the rendered content under this name
     */
    public static function content(string $name, string $content): array
    {
        return [
            'name' => "Render {$name}",
            'ansible.builtin.debug' => ['msg' => "RENDERED {$name}:{{ rendered_content | b64encode }}:END"],
            'vars' => ['rendered_content' => $content],
        ];
    }

    /**
     * @return array<string, mixed> a task that prints what the template renders, as the `template` module would write it
     */
    public static function template(string $name, string $src): array
    {
        return self::content($name, "{{ lookup('ansible.builtin.template', '{$src}') }}");
    }

    /**
     * @return array<string, string> the rendered text by name
     */
    public static function files(string $output): array
    {
        preg_match_all('#"msg": "RENDERED ([^:"]+):([A-Za-z0-9+/=]*):END"#', $output, $found);

        return array_combine($found[1], array_map(fn (string $text): string => (string) base64_decode($text, true), $found[2]));
    }
}
