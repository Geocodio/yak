---
title: Connections work with MCP servers on protocol 2025-03-26 and show the real error
kind: fix
icon: link
---
- A connection to an MCP server that only speaks protocol 2025-03-26, such as Metabase's, now lists its tools instead of failing the check.
- When a check fails, Settings → Connections shows the server's own error, not a general sentence, so you can see why it failed.
- The warning under an open connection no longer touches its header.
