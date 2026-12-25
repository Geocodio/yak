{{ \App\Services\Stacks\StackText::JOINT_TEST }} "{!! $headline !!}" is open. Test the parts together now, and record one walkthrough of the flow that crosses them.

@foreach ($parts as $part)
- `{{ $part['key'] }}` ({!! $part['name'] !!}): {{ $part['repo'] }}, branch `{{ $part['branch'] }}`, {{ $part['pullRequest'] ?? 'no pull request' }}
@endforeach
@if ($left !== '')

Not part of this test: {!! $left !!}
@endif

How to test:

1. Call `add_repository` with the role `context` for each repository above that this thread does not have.
2. Check out each branch in a `git worktree` outside `/workspace` and outside the other checkouts of this thread. `git fetch` the branch first. Several branches of one repository go together into one worktree: merge them there, locally.
3. Run the parts together and test the flow that crosses them.
4. Record that flow as the rules below say. This turn records: they replace the VISUAL CAPTURE rule of your standing instructions. Keep the capture files in `/workspace/.yak-artifacts/`, also when the app runs from a worktree: Yak collects them only there. When there is nothing to see in a browser, record nothing and end with the `skipped` status line.
5. Remove the worktrees, then call `report_joint_test` once with `passed` and a short summary of what you ran. When the test failed, put the key of each part that must change in `must_change`, and no other part: Yak sends exactly these parts back to work. When you could not run the parts together, report `passed` false with an empty `must_change` and say what blocked you.
@if (collect($parts)->contains('isPublic', true))

The summary goes as you write it, and at once, to each part in `must_change`. The work of {!! collect($parts)->where('isPublic', true)->map(fn (array $part): string => "`{$part['key']}`")->implode(', ') !!} is in a public repository, so the summary can end up in public. Leave out everything private: names of people, customers, private repositories and their code, tickets and anything read from a connection.
@endif

Do not change code, commit or push in this turn. After the report, end your turn: when the test passed, with the short summary for a person who was away; when it failed, with one sentence on what goes back.

@include('prompts.partials.visual-capture')
