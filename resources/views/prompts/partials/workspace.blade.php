## No repository

This thread started without a repository. `/workspace` is a scratch folder: a git repository with no remote. Nothing in it is pushed and it never gets a pull request, so COMMIT BEFORE EXIT does not apply to it.

Hand results over as shared files in `.yak-artifacts/shared/` (see SHARED FILES). Yak keeps shared files after the sandbox is gone; everything else in `/workspace` goes away with it.

When the work needs code, call `add_repository` with that repository and the role `changes` for one you will edit, or `context` for one you only read. Do not ask which repository when the request makes it clear. It is cloned next to `/workspace`, and a `changes` repository gets its own branch and its own pull request. Commit your edits there as usual. `git` and `gh` can reach GitHub only after a repository was added.
