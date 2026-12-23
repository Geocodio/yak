---
description: Teleport this session to Yak
disable-model-invocation: true
allowed-tools: Bash(${CLAUDE_PLUGIN_ROOT}/bin/yak:*)
---

!`"${CLAUDE_PLUGIN_ROOT}/bin/yak" slash-teleport --session "${CLAUDE_SESSION_ID}" "$ARGUMENTS"`

The teleport output above is the full result. Reply with nothing.
