

## Questions already answered

{{ ($hasAgentRound = collect($rounds)->contains(fn (array $round): bool => $round['agentNotice'] !== null)) ? 'These were answered earlier in this task.' : 'The person already answered these earlier in this task.' }} Treat the answers as decided and do not ask them again.

@foreach ($rounds as $round)
@if ($round['agentNotice'] !== null)
{!! $round['agentNotice'] !!}

@elseif ($hasAgentRound)
{{ $round['answeredBy'] }} answered these.

@endif
@foreach ($round['answers'] as $answer)
Q: {{ $answer['question'] }}
A: {{ $answer['answer'] }}
@if ($answer['other'] !== null)
Other: {{ $answer['other'] }}
@endif

@endforeach
@if ($round['note'] !== null)
Additional instructions from {{ $round['answeredBy'] }}: {{ $round['note'] }}

@endif
@endforeach
