#### Review rounds in the review status (2026-12-21)

Additions under spec 10.3, so the protocol stays 1.

In the `status` of a review, `stop` also has `rounds`: how often Yak tried to fix the open items since a person last let it go on. `counts.round` is now the number of the last review over the whole life of the pull request. Before, it started again at 0 each time a person let Yak go on.
