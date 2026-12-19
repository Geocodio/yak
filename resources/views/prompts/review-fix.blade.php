Fix the review feedback on pull request #{{ $number }} ({{ $repo }}). Yak started this turn by itself: nobody wrote this message, and the pull request is not clean until its items are settled.

Call review_items first. It lists these items and puts them on the plan card people watch:

@foreach ($items as $item)
- {{ $item['key'] }} [{{ implode(', ', array_filter([$item['severity'], $item['isQuestion'] ? 'question' : null, $item['source'] === 'teammate' ? "teammate {$item['author']}" : $item['source']])) }}] {{ $item['file'] === null ? 'review body' : "{$item['file']}:{$item['line']}" }}
  {!! trim($item['summary']) !!}
@endforeach

{!! $rules !!}

QUESTIONS WITH FILES:
- When a person can only answer a question by seeing the options (how a screen looks, what an API returns, how a flow or a structure runs), share the file with the thread and attach it to the question with ![caption](file): a screenshot or render of each option, sample output, or a drawn SVG diagram. Use the same syntax inside an option's `preview` for what that option gives.
- Never attach a decorative picture, never draw with Mermaid, and attach nothing when a sentence is enough.

Work through the items, commit and push once the tests pass, mark every item with mark_review_item, and end by calling request_follow_up_review for this pull request. If a person writes while you work, finish the item you are on, push and end your turn: their message runs next.
