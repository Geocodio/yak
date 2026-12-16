package fakeyak

import (
	"encoding/json"
	"net/http"
)

// MCPSessionID is the Mcp-Session-Id the fake answers an initialize with.
const MCPSessionID = "fake-session-1"

// mcpRoute answers POST /mcp like Yak's streamable HTTP endpoint: initialize opens a session, tools/list and
// tools/call answer JSON, and a notification answers 202 with no body. MCPStream answers as
// text/event-stream. MCPMissing makes the route answer 404, as a Yak without the feature.
func (s *Server) mcpRoute(w http.ResponseWriter, body []byte) {
	if s.MCPMissing {
		writeErr(w, 404, "not_found", "No such route.", nil)
		return
	}
	var req struct {
		ID     json.RawMessage `json:"id"`
		Method string          `json:"method"`
	}
	_ = json.Unmarshal(body, &req)
	if len(req.ID) == 0 {
		w.WriteHeader(202)
		return
	}
	var result any
	switch req.Method {
	case "initialize":
		w.Header().Set("Mcp-Session-Id", MCPSessionID)
		result = map[string]any{"protocolVersion": "2025-03-26", "serverInfo": map[string]any{"name": "yak"}}
	case "tools/list":
		result = map[string]any{"tools": []any{map[string]any{"name": "list_threads"}}}
	default:
		result = map[string]any{"content": []any{map[string]any{"type": "text", "text": "ok"}}}
	}
	reply, _ := json.Marshal(map[string]any{"jsonrpc": "2.0", "id": req.ID, "result": result})
	if s.MCPStream {
		w.Header().Set("Content-Type", "text/event-stream")
		_, _ = w.Write([]byte("data: " + string(reply) + "\n\n"))
		return
	}
	w.Header().Set("Content-Type", "application/json")
	_, _ = w.Write(reply)
}
