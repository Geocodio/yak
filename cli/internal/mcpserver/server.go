// Package mcpserver is the local MCP server of the plugin: a stdio relay that forwards each JSON-RPC line to
// Yak's MCP endpoint and writes Yak's answer back. When Yak cannot answer, it answers locally with one tool
// whose description says what to do next.
package mcpserver

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"regexp"
	"strings"

	"github.com/geocodio/yak/cli/internal/api"
)

const mcpPath = "/mcp"

// Sentences a person sees when Yak cannot answer.
const (
	NotSignedInText = "Sign in to Yak first: run /yak:yak login."
	NotOfferedText  = "This Yak does not offer these tools yet. Ask your Yak admin to update it."
	UnreachableText = "Yak is unreachable. Check your connection and try again."
)

// MaxLineBytes is the longest request line the server reads; longer lines are dropped.
const MaxLineBytes = 1 << 20

type request struct {
	ID     json.RawMessage `json:"id"`
	Method string          `json:"method"`
	Params json.RawMessage `json:"params"`
}

type rpcError struct {
	Code    int    `json:"code"`
	Message string `json:"message"`
}

type response struct {
	JSONRPC string          `json:"jsonrpc"`
	ID      json.RawMessage `json:"id"`
	Result  any             `json:"result,omitempty"`
	Error   *rpcError       `json:"error,omitempty"`
}

// readLine returns one line without its newline. A line over MaxLineBytes is consumed and reported as tooLong.
func readLine(r *bufio.Reader) (line []byte, tooLong bool, err error) {
	for {
		chunk, e := r.ReadSlice('\n')
		if !tooLong {
			if len(line)+len(chunk) > MaxLineBytes+1 {
				tooLong, line = true, nil
			} else {
				line = append(line, chunk...)
			}
		}
		if errors.Is(e, bufio.ErrBufferFull) {
			continue
		}
		for len(line) > 0 && (line[len(line)-1] == '\n' || line[len(line)-1] == '\r') {
			line = line[:len(line)-1]
		}
		return line, tooLong, e
	}
}

func fail(id json.RawMessage, code int, message string) *response {
	if len(id) == 0 {
		id = json.RawMessage("null")
	}
	return &response{JSONRPC: "2.0", ID: id, Error: &rpcError{code, message}}
}

// Relay reads newline-delimited JSON-RPC from in and posts each line to Yak's MCP endpoint, writing the answers
// to out until in ends. A nil client means nobody is signed in. A request is posted once, never repeated.
func Relay(ctx context.Context, clientFor func() *api.Client, in io.Reader, out io.Writer) error {
	r := bufio.NewReaderSize(in, 64*1024)
	enc := json.NewEncoder(out)
	sessionID := ""
	protocolVersion := ""
	emit := func(line []byte) error {
		var compact bytes.Buffer
		if json.Compact(&compact, line) != nil {
			return nil
		}
		compact.WriteByte('\n')
		_, err := out.Write(compact.Bytes())
		return err
	}
	for {
		line, tooLong, err := readLine(r)
		if len(line) > 0 || tooLong {
			var werr error
			switch {
			case tooLong:
				werr = enc.Encode(fail(nil, -32600, "Request is too long."))
			default:
				werr = relayLine(ctx, clientFor(), line, &sessionID, &protocolVersion, emit, enc)
			}
			if werr != nil {
				return werr
			}
		}
		if err != nil {
			if errors.Is(err, io.EOF) {
				return nil
			}
			return err
		}
	}
}

func relayLine(ctx context.Context, client *api.Client, line []byte, sessionID, protocolVersion *string, emit func([]byte) error, enc *json.Encoder) error {
	var req request
	if json.Unmarshal(line, &req) != nil {
		return enc.Encode(fail(nil, -32700, "Parse error."))
	}
	if client == nil {
		return answerLocally(enc, req, NotSignedInText)
	}
	headers := http.Header{"Accept": {"application/json, text/event-stream"}}
	if *sessionID != "" {
		headers.Set("Mcp-Session-Id", *sessionID)
	}
	mirrorHeaders(headers, req, protocolVersion)
	if req.Method == "initialize" {
		var initialize struct {
			ProtocolVersion string `json:"protocolVersion"`
		}
		if json.Unmarshal(req.Params, &initialize) == nil {
			*protocolVersion = initialize.ProtocolVersion
		}
	}
	data, header, err := client.PostRaw(ctx, mcpPath, line, headers)
	if err != nil {
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if e, ok := api.AsError(err); ok && e.Body["jsonrpc"] != nil {
			if len(req.ID) == 0 {
				return nil
			}
			raw, _ := json.Marshal(e.Body)
			return emit(raw)
		}
		if e, ok := api.AsError(err); ok && e.Status == http.StatusNotFound {
			*sessionID = ""
		}
		return answerLocally(enc, req, sentenceFor(err))
	}
	if id := header.Get("Mcp-Session-Id"); id != "" {
		*sessionID = id
	}
	if strings.HasPrefix(header.Get("Content-Type"), "text/event-stream") {
		for _, message := range sseMessages(data) {
			if err := emit(message); err != nil {
				return err
			}
		}
		return nil
	}
	if len(bytes.TrimSpace(data)) == 0 {
		return nil
	}
	return emit(data)
}

var plainHeaderValue = regexp.MustCompile(`^[\x21-\x7E]([\x20-\x7E\t]*[\x21-\x7E])?$`)

// headerValue encodes a body value for a header the way Laravel MCP reads it back: plain text as it is, anything
// else as base64.
func headerValue(value string) string {
	if !(strings.HasPrefix(value, "=?base64?") && strings.HasSuffix(value, "?=")) && plainHeaderValue.MatchString(value) {
		return value
	}
	return "=?base64?" + base64.StdEncoding.EncodeToString([]byte(value)) + "?="
}

// mirrorHeaders copies the method, name and protocol version of a message into the headers that Yak compares them
// with: a request whose body names them is refused when the headers differ. The protocol version comes from the
// body's _meta when it has one, and otherwise from the version the client negotiated in initialize, which Yak
// requires on any request that carries _meta. Each name header is set only when the body has the name.
func mirrorHeaders(headers http.Header, req request, protocolVersion *string) {
	if req.Method == "" {
		return
	}
	headers.Set("Mcp-Method", req.Method)
	var params struct {
		Name string `json:"name"`
		URI  string `json:"uri"`
		Meta struct {
			ProtocolVersion string `json:"io.modelcontextprotocol/protocolVersion"`
		} `json:"_meta"`
	}
	_ = json.Unmarshal(req.Params, &params)
	switch {
	case params.Meta.ProtocolVersion != "":
		headers.Set("Mcp-Protocol-Version", params.Meta.ProtocolVersion)
	case *protocolVersion != "":
		headers.Set("Mcp-Protocol-Version", *protocolVersion)
	}
	name := params.Name
	if req.Method == "resources/read" {
		name = params.URI
	}
	if name != "" && (req.Method == "tools/call" || req.Method == "prompts/get" || req.Method == "resources/read") {
		headers.Set("Mcp-Name", headerValue(name))
	}
}

// sseMessages returns the data payload of each event in an event stream body.
func sseMessages(body []byte) [][]byte {
	var messages [][]byte
	var current []string
	flush := func() {
		if len(current) > 0 {
			messages = append(messages, []byte(strings.Join(current, "\n")))
			current = nil
		}
	}
	for _, l := range strings.Split(string(body), "\n") {
		l = strings.TrimRight(l, "\r")
		if l == "" {
			flush()
		} else if data, ok := strings.CutPrefix(l, "data:"); ok {
			current = append(current, strings.TrimPrefix(data, " "))
		}
	}
	flush()
	return messages
}

func sentenceFor(err error) string {
	if e, ok := api.AsError(err); ok {
		switch {
		case errors.Is(err, api.ErrProtocolTooOld):
			return api.ErrProtocolTooOld.Message
		case e.Status == http.StatusNotFound:
			return NotOfferedText
		case e.Status == http.StatusUnauthorized:
			return NotSignedInText
		case e.Message != "":
			return e.Message
		}
	}
	return UnreachableText
}

// answerLocally answers one request with sentence as the only tool: the tool's description for tools/list, a tool
// error for tools/call. A notification gets no reply.
func answerLocally(enc *json.Encoder, req request, sentence string) error {
	if len(req.ID) == 0 {
		return nil
	}
	ok := func(result any) error {
		return enc.Encode(&response{JSONRPC: "2.0", ID: req.ID, Result: result})
	}
	switch req.Method {
	case "initialize":
		var p struct {
			ProtocolVersion string `json:"protocolVersion"`
		}
		_ = json.Unmarshal(req.Params, &p)
		return ok(map[string]any{
			"protocolVersion": p.ProtocolVersion,
			"capabilities":    map[string]any{"tools": map[string]any{}},
			"serverInfo":      map[string]any{"name": "yak", "version": "1"},
		})
	case "ping":
		return ok(map[string]any{})
	case "tools/list":
		return ok(map[string]any{"tools": []any{map[string]any{
			"name": "yak", "description": sentence, "inputSchema": map[string]any{"type": "object"},
		}}})
	case "tools/call":
		return ok(map[string]any{"content": []any{map[string]any{"type": "text", "text": sentence}}, "isError": true})
	}
	return enc.Encode(fail(req.ID, -32603, sentence))
}
