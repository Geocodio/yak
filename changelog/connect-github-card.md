---
title: "Yak acts as you on GitHub when you ask it to"
kind: feature
icon: link
---
- In a turn you start in Yak or send from Slack, Yak's GitHub commands run as your own GitHub account, so GitHub's permissions decide what it can do. If you have not connected GitHub, the thread shows a Connect GitHub card, and the work goes on once you connect.
- Yak still never merges, and work nobody asked for, such as automations and CI fixes, keeps running as the Yak app.
- While Yak works as you, a teammate's open terminal gets a 10 second warning and then pauses until the turn ends, a teammate's SSH session is closed after the warning, and nobody else can open a shell or edit sandbox files.
