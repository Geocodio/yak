---
title: Sync a branch with main from a clearer CI card
kind: feature
icon: git-branch
image: ci-card-sync-branch.webp
---
- When CI fails on a branch that is behind, the card says how many commits are missing and syncs the branch in one click.
- If the sync hits conflicts, the branch stays as it is and you can let Yak resolve them.
- The card is calmer: red marks only the jobs that failed, and each tick is one CI job.
