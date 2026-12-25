---
title: Long threads compact sooner on the 5.6 models
kind: feature
icon: gauge
---
- Threads on Opus 5.6 and Sonnet 5.6 now compact at about 367k tokens instead of 967k, which is Claude's recommended setting and uses fewer tokens.
- Threads on these models with no effort chosen now run at medium instead of high; pick an effort in the model menu to change it.
- A thread that is already larger than 400k tokens can stay large until you send /compact once.
