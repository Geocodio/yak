@php
    $label = 'font-size:11px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;color:#9a9ea8;padding-bottom:10px;';
    $section = 'padding:18px 24px;border-top:1px solid #ebecef;';
    [$badgeClass, $badgeColors] = match ($tone) {
        'ok' => ['em-ok', 'background-color:#ebf4ea;color:#3e8e38;'],
        'warn' => ['em-warn', 'background-color:#fbf1e6;color:#b8641a;'],
        default => ['em-chip', 'background-color:#f5f6f8;color:#282a30;'],
    };
@endphp
<x-mail.layout :preheader="$sentence">
    <x-slot:footer>Replies to this email aren't read.@if ($footer)<br>{{ $footer }}@endif</x-slot:footer>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr><td class="em-pad em-text" style="padding:24px 24px 18px;color:#282a30;">
            <span class="{{ $badgeClass }}" style="display:inline-block;padding:3px 10px;border-radius:999px;{{ $badgeColors }}font-size:12px;font-weight:600;">&#9679;&nbsp; {{ $badge }}</span>
            <h1 style="margin:12px 0 6px;font-size:21px;line-height:1.3;font-weight:650;letter-spacing:-0.01em;">{{ $title }}</h1>
            <p class="em-muted" style="margin:0;font-size:14px;line-height:1.5;color:#6b6f7a;">{{ $sentence }}</p>
        </td></tr>
        @if ($buttons !== [])
        <tr><td class="em-pad" style="padding:0 24px 22px;">
            @foreach ($buttons as $text => $url)
                <a class="{{ $loop->first ? 'em-button' : 'em-ghost' }}" href="{{ $url }}" style="display:inline-block;margin:0 6px 6px 0;padding:10px 17px;border-radius:8px;{{ $loop->first ? 'border:1px solid #503ba3;background-color:#503ba3;color:#ffffff;' : 'border:1px solid #e0e1e6;background-color:#ffffff;color:#282a30;' }}font-size:14px;font-weight:600;text-decoration:none;">{{ $text }}</a>
            @endforeach
        </td></tr>
        @endif
        @foreach ($sections as $heading => $rows)
        <tr><td class="em-pad em-border em-text" style="{{ $section }}color:#282a30;">
            <div class="em-faint" style="{{ $label }}">{{ $heading }}</div>
            @if (is_string($rows))
                <div class="em-note" style="padding:12px 14px;border-radius:8px;background-color:#fbf5e3;color:#282a30;font-size:14px;line-height:1.5;">{!! nl2br(e($rows)) !!}</div>
            @else
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                @foreach ($rows as $row)
                <tr><td style="padding:{{ $loop->first ? '0' : '12px' }} 0 0;font-size:14px;line-height:1.45;">
                    @if ($row['url'] ?? null)<a class="em-link" href="{{ $row['url'] }}" style="color:#503ba3;font-weight:600;">{{ $row['text'] }}</a>@else<span style="font-weight:600;">{{ $row['text'] }}</span>@endif
                    <div class="em-muted" style="font-size:13px;color:#6b6f7a;">{{ $row['detail'] }}</div>
                </td></tr>
                @endforeach
            </table>
            @endif
        </td></tr>
        @endforeach
    </table>
</x-mail.layout>
