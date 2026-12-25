## Repositories in this thread

@if($repositories->count() > 1)
This thread works in more than one repository. Use absolute paths between them.

@endif
@foreach($repositories as $repository)
- `{{ $repository->sandbox_path }}`: {{ $repository->repo }} ({{ $repository->role->value }})
@endforeach

@if($repositories->contains(fn ($repository) => $repository->role === \App\Enums\RepositoryRole::Primary))
The primary repository is at `/workspace` and is where you start. It gets a pull request, and so does every repository marked `changes`.
@else
Every repository marked `changes` gets a pull request.
@endif
Repositories marked `context` are for reading; edits there are throwaway, are discarded with the sandbox and never get a pull request.

To link one repository into another, use absolute paths, for example a composer `path` repository with `url: /home/yak/extras/lib` or `npm install --no-save /home/yak/extras/lib`. Never commit those local links, and never push from a `context` repository on your own: its edits are throwaway. A push to it follows BRANCH DISCIPLINE like a push to any other repository of this thread.
@foreach($publicRepositories as $publicRepository)

{{ $publicRepository }} is public on GitHub. It is for reading only. Give its work to a sub-thread. The brief and every message for that sub-thread go there at once, and what you write in them can end up in a public branch. Leave out everything private: names of people, customers, private repositories, tickets and anything read from a connection.
@endforeach
