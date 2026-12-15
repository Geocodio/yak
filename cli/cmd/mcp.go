package cmd

import (
	"context"

	"github.com/geocodio/yak/cli/internal/mcpserver"
)

func init() { commands["mcp"] = runMCP }

// runMCP relays to Yak. Without a saved sign-in the relay gets no client and answers with the sign-in sentence.
func runMCP(ctx *Context, _ []string) int {
	client, _, _ := authedClient(ctx)
	if err := mcpserver.Relay(context.Background(), client, ctx.Stdin, ctx.Stdout); err != nil {
		return 1
	}
	return 0
}
