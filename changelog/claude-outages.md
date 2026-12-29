---
title: Yak waits when Claude is down, then goes on
kind: feature
icon: refresh-cw
---
- When Claude's API is overloaded or cannot be reached, Yak keeps the request open and tries again after 5, 10 and 20 minutes.
- A card in the thread says why it waits and when it goes on, with Try now and Stop.
- The raw "API Error" text is gone from replies: a short line says what happened.
