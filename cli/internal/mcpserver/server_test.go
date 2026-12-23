package mcpserver

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"io"
	"net/http"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/fakeyak"
	"github.com/geocodio/yak/cli/internal/version"
)

func rig(t *testing.T) (*fakeyak.Server, *api.Client) {
	t.Helper()
	srv := fakeyak.New(t)
	token := srv.AddDevice("laptop").Token
	client := api.New(srv.URL(), token, nil, "yak-cli/test")
	client.Backoff = func(context.Context, int) error { return nil }
	return srv, client
}

func relay(t *testing.T, client *api.Client, input ...string) []map[string]any {
	t.Helper()
	return relayWith(t, func() *api.Client { return client }, input...)
}

func relayWith(t *testing.T, clientFor func() *api.Client, input ...string) []map[string]any {
	t.Helper()
	var out bytes.Buffer
	if err := Relay(context.Background(), clientFor, strings.NewReader(strings.Join(input, "\n")+"\n"), &out); err != nil {
		t.Fatal(err)
	}
	var replies []map[string]any
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		if l == "" {
			continue
		}
		var m map[string]any
		if err := json.Unmarshal([]byte(l), &m); err != nil {
			t.Fatalf("%q: %v", l, err)
		}
		replies = append(replies, m)
	}
	return replies
}

const (
	initializeLine = `{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}`
	listLine       = `{"jsonrpc":"2.0","id":2,"method":"tools/list"}`
	callLine       = `{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_threads"}}`
	notifyLine     = `{"jsonrpc":"2.0","method":"notifications/initialized"}`
)

func localText(t *testing.T, reply map[string]any) string {
	t.Helper()
	result := reply["result"].(map[string]any)
	if tools, ok := result["tools"].([]any); ok {
		return tools[0].(map[string]any)["description"].(string)
	}
	if result["isError"] != true {
		t.Fatalf("not a tool error: %v", reply)
	}
	return result["content"].([]any)[0].(map[string]any)["text"].(string)
}

func TestRelaysToolsList(t *testing.T) {
	_, client := rig(t)
	r := relay(t, client, listLine)
	tools := r[0]["result"].(map[string]any)["tools"].([]any)
	if len(r) != 1 || tools[0].(map[string]any)["name"] != "list_threads" {
		t.Fatal(r)
	}
}

func TestSessionIDIsSentBack(t *testing.T) {
	srv, client := rig(t)
	relay(t, client, initializeLine, notifyLine, listLine)
	var seen []string
	for _, l := range srv.Requests() {
		seen = append(seen, l.Header.Get("Mcp-Session-Id"))
	}
	if len(seen) != 3 || seen[0] != "" || seen[1] != fakeyak.MCPSessionID || seen[2] != fakeyak.MCPSessionID {
		t.Fatalf("%q", seen)
	}
}

func TestNotificationGetsNoReply(t *testing.T) {
	_, client := rig(t)
	if r := relay(t, client, notifyLine); len(r) != 0 {
		t.Fatal(r)
	}
}

func TestNotificationGetsNoReplyWhenCallFails(t *testing.T) {
	srv, client := rig(t)
	srv.MCPMissing = true
	if r := relay(t, client, notifyLine); len(r) != 0 {
		t.Fatal(r)
	}
	if r := relay(t, nil, notifyLine); len(r) != 0 {
		t.Fatal(r)
	}
}

func TestEventStreamAnswerIsUnwrapped(t *testing.T) {
	srv, client := rig(t)
	srv.MCPStream = true
	r := relay(t, client, listLine)
	if len(r) != 1 || r[0]["id"].(float64) != 2 {
		t.Fatal(r)
	}
}

func TestJSONRPCErrorBodyIsRelayedNotReplaced(t *testing.T) {
	// The Laravel transport answers an unknown method with HTTP 404 and a JSON-RPC error body.
	hc := &http.Client{Transport: roundTrip(func(*http.Request) (*http.Response, error) {
		return &http.Response{StatusCode: 404, Header: http.Header{}, Body: bodyOf(`{"jsonrpc":"2.0","id":2,"error":{"code":-32601,"message":"Method not found"}}`)}, nil
	})}
	client := api.New("http://yak.test", "tok", hc, "yak-cli/test")
	r := relay(t, client, listLine)
	if r[0]["error"].(map[string]any)["message"] != "Method not found" {
		t.Fatal(r)
	}
}

func TestNotSignedIn(t *testing.T) {
	r := relay(t, nil, initializeLine, listLine, callLine)
	if len(r) != 3 || r[0]["result"] == nil {
		t.Fatal(r)
	}
	if localText(t, r[1]) != NotSignedInText || localText(t, r[2]) != NotSignedInText {
		t.Fatal(r)
	}
}

func TestProtocolTooOldGivesUpdateSentence(t *testing.T) {
	srv, client := rig(t)
	srv.MinProtocol = version.ProtocolVersion + 1
	r := relay(t, client, listLine, callLine)
	if localText(t, r[0]) != api.ErrProtocolTooOld.Message || localText(t, r[1]) != api.ErrProtocolTooOld.Message {
		t.Fatal(r)
	}
}

func TestMissingEndpointGivesNotOfferedSentence(t *testing.T) {
	srv, client := rig(t)
	srv.MCPMissing = true
	r := relay(t, client, listLine, callLine)
	if localText(t, r[0]) != NotOfferedText || localText(t, r[1]) != NotOfferedText {
		t.Fatal(r)
	}
}

func TestDroppedConnectionGivesUnreachableSentence(t *testing.T) {
	srv, client := rig(t)
	srv.InjectFault(fakeyak.Fault{Match: "/mcp", Kind: fakeyak.FaultDrop, Times: 10})
	r := relay(t, client, callLine)
	if localText(t, r[0]) != UnreachableText {
		t.Fatal(r)
	}
}

func TestCallThatTimesOutIsSentOnce(t *testing.T) {
	srv, client := rig(t)
	client.TimeoutFor = func(string, int) time.Duration { return 100 * time.Millisecond }
	var attempts atomic.Int32
	srv.OnRequest = func(*http.Request) { attempts.Add(1) }
	srv.InjectFault(fakeyak.Fault{Match: "/mcp", Kind: fakeyak.FaultStall, Times: 10})
	r := relay(t, client, callLine)
	if attempts.Load() != 1 || localText(t, r[0]) != UnreachableText {
		t.Fatalf("%d attempts, %v", attempts.Load(), r)
	}
}

func TestParseErrorAndLongLine(t *testing.T) {
	_, client := rig(t)
	r := relay(t, client, `not json`, strings.Repeat("a", MaxLineBytes+10))
	if len(r) != 2 || r[0]["error"].(map[string]any)["code"].(float64) != -32700 || r[1]["error"].(map[string]any)["code"].(float64) != -32600 {
		t.Fatal(r)
	}
}

func TestMCPPathGetsSixtySecondTimeout(t *testing.T) {
	if got := api.New("http://yak.test", "", nil, "").TimeoutFor("/mcp", 100); got < 60*time.Second {
		t.Fatal(got)
	}
}

func TestFailedNotificationWithJSONRPCBodyGetsNoReply(t *testing.T) {
	hc := &http.Client{Transport: roundTrip(func(*http.Request) (*http.Response, error) {
		return &http.Response{StatusCode: 400, Header: http.Header{}, Body: bodyOf(`{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"bad"}}`)}, nil
	})}
	if r := relay(t, api.New("http://yak.test", "tok", hc, "yak-cli/test"), notifyLine); len(r) != 0 {
		t.Fatal(r)
	}
}

func TestExpiredSessionIsForgotten(t *testing.T) {
	_, client := rig(t)
	calls := 0
	var sessions []string
	client.HTTP = &http.Client{Transport: roundTrip(func(r *http.Request) (*http.Response, error) {
		calls++
		sessions = append(sessions, r.Header.Get("Mcp-Session-Id"))
		if calls == 2 {
			return &http.Response{StatusCode: 404, Header: http.Header{}, Body: bodyOf(`{"error":"not_found"}`)}, nil
		}
		return http.DefaultTransport.RoundTrip(r)
	})}
	relay(t, client, initializeLine, listLine, callLine)
	if len(sessions) != 3 || sessions[1] != fakeyak.MCPSessionID || sessions[2] != "" {
		t.Fatalf("%q", sessions)
	}
}

func TestSignInMidSessionIsPickedUp(t *testing.T) {
	_, client := rig(t)
	var signedIn atomic.Bool
	clientFor := func() *api.Client {
		if signedIn.Load() {
			return client
		}
		return nil
	}
	pipeIn, pipeOut := io.Pipe()
	outReader, outWriter := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := Relay(context.Background(), clientFor, pipeIn, outWriter)
		outWriter.Close()
		done <- err
	}()
	lines := bufio.NewScanner(outReader)
	io.WriteString(pipeOut, listLine+"\n")
	if !lines.Scan() || !strings.Contains(lines.Text(), "Sign in to Yak") {
		t.Fatal(lines.Text())
	}
	signedIn.Store(true)
	io.WriteString(pipeOut, listLine+"\n")
	if !lines.Scan() || !strings.Contains(lines.Text(), "list_threads") {
		t.Fatal(lines.Text())
	}
	pipeOut.Close()
	if err := <-done; err != nil {
		t.Fatal(err)
	}
}

func TestMessageHeadersMirrorTheBody(t *testing.T) {
	srv, client := rig(t)
	relay(t, client,
		`{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"list_threads","_meta":{"io.modelcontextprotocol/protocolVersion":"2026-06-30"}}}`,
		`{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"find thréads"}}`,
		listLine,
	)
	requests := srv.Requests()
	if len(requests) != 3 {
		t.Fatalf("%d requests", len(requests))
	}
	first, second, third := requests[0].Header, requests[1].Header, requests[2].Header
	if first.Get("Mcp-Method") != "tools/call" || first.Get("Mcp-Name") != "list_threads" || first.Get("Mcp-Protocol-Version") != "2026-06-30" {
		t.Fatalf("%v", first)
	}
	if second.Get("Mcp-Name") != "=?base64?"+base64.StdEncoding.EncodeToString([]byte("find thréads"))+"?=" || second.Get("Mcp-Protocol-Version") != "" {
		t.Fatalf("%v", second)
	}
	if third.Get("Mcp-Method") != "tools/list" || third.Get("Mcp-Name") != "" {
		t.Fatalf("%v", third)
	}
}

func TestNegotiatedProtocolVersionIsSentWhenBodyHasNone(t *testing.T) {
	srv, client := rig(t)
	relay(t, client,
		`{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}`,
		`{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_threads","_meta":{"io.modelcontextprotocol/clientCapabilities":{}}}}`,
	)
	requests := srv.Requests()
	if len(requests) != 2 || requests[1].Header.Get("Mcp-Protocol-Version") != "2025-06-18" {
		t.Fatalf("%d requests, %v", len(requests), requests)
	}
}
