@foreach ($fixes as $fix)
  An earlier fix did not work{{ $fix->sha === null ? '' : " (commit {$fix->sha})" }}{!! filled($fix->why) ? ': ' . trim($fix->why) : '.' !!}{!! filled($fix->review_answer) ? ' The review then said: ' . trim($fix->review_answer) : '' !!}
@endforeach
@if (count($fixes) > 0)
  Read what the earlier fix changed and find the cause it missed. Solve it in another way.
@endif
