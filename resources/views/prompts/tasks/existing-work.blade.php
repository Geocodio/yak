## The work you continue

You are on the branch `{!! $branch !!}`, which has commits from before this thread. @if($pullRequestNumber !== null)It is the branch of pull request #{{ $pullRequestNumber }}, which is open. Read the pull request, its description and the commits on the branch before you start.
@else
It has no pull request yet. Read the commits on the branch before you start.
@endif
@unless($isResearch)

- Work on top of the branch. Other people can push to it too, so add new commits only: never amend, rebase, reset or force-push.
- Keep the changes that are there, unless the request asks for something else.
@if($pullRequestNumber !== null)
- The author wrote the title and the description of the pull request. Do not edit them, unless the request asks for it.
@endif
@endunless
