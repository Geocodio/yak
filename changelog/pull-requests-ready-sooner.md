---
title: Pull requests are ready to merge sooner
kind: feature
icon: sparkles
---
- Before it commits, Yak runs the tests that cover its change and leaves the whole suite to your CI.
- Nits no longer start a fix or a review by themselves, and clean merges of your default branch are not reviewed again.
- The pull request opens at once when no workflow runs on a branch push, and Yak does not repeat a failure your default branch has too.
