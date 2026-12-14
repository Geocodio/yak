{!! $badge !!}: {!! $title !!}

{!! $sentence !!}

@foreach ($buttons as $text => $url)
{!! $text !!}: {!! $url !!}
@endforeach
@foreach ($sections as $heading => $rows)

{!! $heading !!}
@if (is_string($rows))
{!! $rows !!}
@else
@foreach ($rows as $row)
- {!! $row['text'] !!}: {!! $row['detail'] !!}{!! ($row['url'] ?? null) ? " {$row['url']}" : '' !!}
@endforeach
@endif
@endforeach

Replies to this email aren't read.
@if ($footer)
{!! $footer !!}
@endif
