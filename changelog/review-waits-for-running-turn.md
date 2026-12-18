---
title: Review comments wait for the turn Yak is working on
kind: fix
icon: message-circle-question
---
- A pull request review that arrives while Yak is working on a thread now waits in the queue until that turn ends. Before, it could hide a question Yak had just asked, and the thread looked stuck on "Yak is working" until the question timed out.
- When Yak restarts while a question is open, it can ask the question again.
