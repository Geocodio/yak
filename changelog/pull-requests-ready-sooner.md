---
title: Pull requests are ready to merge sooner
kind: feature
icon: sparkles
---
- Before it commits, Yak now runs the tests that cover its change and leaves the whole suite to your CI.
- Nits no longer start a fix or a review by themselves, and Yak stops after two rounds when only should-fix findings are left.
- Merging your default branch into a pull request with a clean review no longer starts another review.
