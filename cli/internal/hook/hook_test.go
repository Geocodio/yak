package hook

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/config"
	"github.com/geocodio/yak/cli/internal/fakeyak"
	"github.com/geocodio/yak/cli/internal/link"
	"github.com/geocodio/yak/cli/internal/session"
)

const sid = "4f1c0c9e-7b53-4a52-9f7d-1c2b3a4d5e6f"

type rig struct {
	dir   string
	srv   *fakeyak.Server
	deps  HookDeps
	built *int32
}

func newRig(t *testing.T) *rig {
	t.Helper()
	srv := fakeyak.New(t)
	tok := srv.AddDevice("work mac")
	var built int32
	r := &rig{dir: t.TempDir(), srv: srv, built: &built}
	r.deps = HookDeps{ConfigDir: r.dir, API: func() (*api.Client, bool) {
		atomic.AddInt32(&built, 1)
		return api.New(srv.URL(), tok.Token, http.DefaultClient, "yak-cli/test"), true
	}}
	return r
}

func (r *rig) marker(t *testing.T, owner string, thread int) {
	t.Helper()
	if err := config.WriteMarker(r.dir, sid, config.Marker{ThreadID: thread, TeleportID: "tp1", Owner: owner}); err != nil {
		t.Fatal(err)
	}
}

func (r *rig) deviceThread(id int) {
	d := r.srv.Devices
	for _, dev := range d {
		r.srv.Threads[id] = &fakeyak.Thread{ID: id, OwnerSide: "device", OwnerDevice: &api.OwnerDevice{ID: dev.ID, Name: dev.Name}}
	}
}

func msg(id int, text string) api.StackMessage {
	m := api.StackMessage{ID: id, Kind: "result", Text: text}
	m.FromThread.ID, m.FromThread.Title = 55, "Research: cache"
	return m
}

func TestNoMarkerNoOutputNoNetwork(t *testing.T) {
	r := newRig(t)
	in := Input{SessionID: sid, Source: "resume"}
	if SessionStart(r.deps, in) != "" || UserPromptSubmit(r.deps, in) != "" {
		t.Fatal("printed without a marker")
	}
	if *r.built != 0 || len(r.srv.Requests()) != 0 {
		t.Fatal("touched the network")
	}
}

func TestNoMarkerPathDoesNotConstructClient(t *testing.T) {
	d := HookDeps{ConfigDir: t.TempDir(), API: func() (*api.Client, bool) { t.Fatal("client constructed"); return nil, false }}
	UserPromptSubmit(d, Input{SessionID: sid})
	SessionStart(d, Input{SessionID: sid, Source: "resume"})
}

func TestYakOwnerBlocksWithoutNetwork(t *testing.T) {
	r := newRig(t)
	r.marker(t, "yak", 42)
	out := UserPromptSubmit(r.deps, Input{SessionID: sid})
	if !strings.Contains(out, `"decision":"block"`) || !strings.Contains(out, "This session is on Yak.") {
		t.Fatalf("got %s", out)
	}
	if *r.built != 0 {
		t.Fatal("network used")
	}
}

func TestDeviceOwnerPrintsStackMessagesAndAcks(t *testing.T) {
	r := newRig(t)
	r.marker(t, "device", 42)
	r.deviceThread(42)
	r.srv.AddStackMessage(42, msg(311, "Use redis"))
	out := UserPromptSubmit(r.deps, Input{SessionID: sid})
	if !strings.Contains(out, `"hookEventName":"UserPromptSubmit"`) || !strings.Contains(out, "Use redis") {
		t.Fatalf("got %s", out)
	}
	acked := false
	for _, q := range r.srv.Requests() {
		if q.Method == "POST" && strings.HasSuffix(q.Path, "/stack-messages/ack") && strings.Contains(string(q.Body), "311") {
			acked = true
		}
	}
	if !acked {
		t.Fatal("no ack")
	}
}

func TestRepeatedMessageIdsNotReprinted(t *testing.T) {
	r := newRig(t)
	r.marker(t, "device", 42)
	r.deviceThread(42)
	r.srv.AddStackMessage(42, msg(311, "Use redis"))
	UserPromptSubmit(r.deps, Input{SessionID: sid})
	// A crash before the ack would have left the message on the server; simulate by resetting the server side.
	r.srv.ResetAcks(42)
	if out := UserPromptSubmit(r.deps, Input{SessionID: sid}); out != "" {
		t.Fatalf("reprinted: %s", out)
	}
}

func TestNotOwner409Silent(t *testing.T) {
	r := newRig(t)
	r.marker(t, "device", 42)
	r.srv.Threads[42] = &fakeyak.Thread{ID: 42, OwnerSide: "yak"}
	if out := UserPromptSubmit(r.deps, Input{SessionID: sid}); out != "" {
		t.Fatal(out)
	}
}

func TestStatusErrorsSilent(t *testing.T) {
	for _, status := range []int{426, 401} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			w.WriteHeader(status)
			_, _ = w.Write([]byte(`{"error":"x","message":"m"}`))
		}))
		defer srv.Close()
		dir := t.TempDir()
		_ = config.WriteMarker(dir, sid, config.Marker{ThreadID: 42, TeleportID: "tp", Owner: "device"})
		d := HookDeps{ConfigDir: dir, API: func() (*api.Client, bool) { return api.New(srv.URL, "t", nil, "ua"), true }}
		if out := UserPromptSubmit(d, Input{SessionID: sid}); out != "" {
			t.Fatalf("%d printed %s", status, out)
		}
	}
}

func TestServerDownSilent(t *testing.T) {
	srv := httptest.NewServer(http.NotFoundHandler())
	url := srv.URL
	srv.Close()
	dir := t.TempDir()
	_ = config.WriteMarker(dir, sid, config.Marker{ThreadID: 42, TeleportID: "tp", Owner: "device"})
	d := HookDeps{ConfigDir: dir, API: func() (*api.Client, bool) { return api.New(url, "t", nil, "ua"), true }}
	if out := UserPromptSubmit(d, Input{SessionID: sid}); out != "" {
		t.Fatal(out)
	}
}

func TestNoteOnlyOnResumeAndOnlyOnce(t *testing.T) {
	r := newRig(t)
	_ = config.WriteNote(r.dir, sid, "You are on your computer now.")
	if out := SessionStart(r.deps, Input{SessionID: sid, Source: "startup"}); out != "" {
		t.Fatal("printed on startup")
	}
	out := SessionStart(r.deps, Input{SessionID: sid, Source: "resume"})
	if !strings.Contains(out, `"hookEventName":"SessionStart"`) || !strings.Contains(out, "You are on your computer now.") {
		t.Fatalf("got %s", out)
	}
	if out := SessionStart(r.deps, Input{SessionID: sid, Source: "resume"}); out != "" {
		t.Fatal("printed twice")
	}
}

func TestBadStdinIsRejected(t *testing.T) {
	for _, s := range []string{"", "not json", "{", strings.Repeat("x", MaxInputBytes+10)} {
		if _, ok := ReadInput(strings.NewReader(s)); ok {
			t.Errorf("accepted %.10q", s)
		}
	}
}

func TestMarkerForOtherSessionIgnored(t *testing.T) {
	r := newRig(t)
	r.marker(t, "yak", 42)
	other := "11111111-7b53-4a52-9f7d-1c2b3a4d5e6f"
	if out := UserPromptSubmit(r.deps, Input{SessionID: other}); out != "" {
		t.Fatal(out)
	}
	if out := UserPromptSubmit(r.deps, Input{SessionID: "../../etc/passwd"}); out != "" {
		t.Fatal(out)
	}
}

func TestYakOwnedBlockNamesBothWaysOut(t *testing.T) {
	r := newRig(t)
	r.marker(t, "yak", 42)
	r.deps.Binary = "/opt/yak/bin/yak"
	var v struct{ Reason string }
	if err := json.Unmarshal([]byte(UserPromptSubmit(r.deps, Input{SessionID: sid})), &v); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"'/opt/yak/bin/yak' teleport 42", "'/opt/yak/bin/yak' marker clear " + sid, "local session"} {
		if !strings.Contains(v.Reason, want) {
			t.Errorf("reason %q lacks %q", v.Reason, want)
		}
	}
}

func TestSessionStartRefreshesHandlerWhenBinaryMoved(t *testing.T) {
	home := t.TempDir()
	record := link.RegisteredBinaryPath(home)
	calls := 0
	deps := HookDeps{Binary: "/new/yak", Home: home, RefreshHandler: func() { calls++ }}
	SessionStart(deps, Input{SessionID: sid, Source: "startup"})
	if calls != 0 {
		t.Fatal("refreshed without a record")
	}
	_ = os.MkdirAll(filepath.Dir(record), 0o755)
	_ = os.WriteFile(record, []byte("/new/yak"), 0o644)
	SessionStart(deps, Input{SessionID: sid, Source: "startup"})
	if calls != 0 {
		t.Fatal("refreshed with an unchanged path")
	}
	_ = os.WriteFile(record, []byte("/old/yak"), 0o644)
	SessionStart(deps, Input{SessionID: sid, Source: "startup"})
	if calls != 1 {
		t.Fatalf("calls %d", calls)
	}
	deps.RefreshHandler = nil
	SessionStart(deps, Input{SessionID: sid, Source: "startup"})
}

func slashDeps(calls *[][]string) HookDeps {
	return HookDeps{RunTeleport: func(args []string) (string, int) {
		*calls = append(*calls, args)
		return "Yak has the thread.\n", 0
	}}
}

func TestSlashTeleportPromptIsHandledByTheHookWithoutAModelTurn(t *testing.T) {
	var calls [][]string
	for _, prompt := range []string{`/yak teleport "fix x"`, `/yak:yak teleport "fix x"`} {
		out := UserPromptSubmit(slashDeps(&calls), Input{SessionID: sid, Prompt: prompt})
		var got map[string]string
		if err := json.Unmarshal([]byte(out), &got); err != nil || got["decision"] != "block" || got["reason"] != "Yak has the thread." {
			t.Fatalf("%q: %q", prompt, out)
		}
	}
	if len(calls) != 2 || strings.Join(calls[0], "|") != "--message|fix x" {
		t.Fatalf("%v", calls)
	}
}

func TestOtherPromptsAreUntouched(t *testing.T) {
	var calls [][]string
	for _, prompt := range []string{"hello", "/yak", "/yakteleport", "please /yak teleport", "/yak teleportation"} {
		if out := UserPromptSubmit(slashDeps(&calls), Input{SessionID: sid, Prompt: prompt}); out != "" {
			t.Errorf("%q: %q", prompt, out)
		}
	}
	if len(calls) != 0 {
		t.Fatal(calls)
	}
}

func TestSlashTeleportWithBadQuotesBlocksWithUsage(t *testing.T) {
	var calls [][]string
	out := UserPromptSubmit(slashDeps(&calls), Input{SessionID: sid, Prompt: `/yak teleport 42 "oops`})
	if !strings.Contains(out, `"decision":"block"`) || !strings.Contains(out, "unbalanced quote") || len(calls) != 0 {
		t.Fatal(out, calls)
	}
}

func TestSlashTeleportFromAYakOwnedSessionIsBlockedWithTheMarkerText(t *testing.T) {
	r := newRig(t)
	r.marker(t, "yak", 7)
	var calls [][]string
	r.deps.RunTeleport = slashDeps(&calls).RunTeleport
	out := UserPromptSubmit(r.deps, Input{SessionID: sid, Prompt: "/yak teleport"})
	if !strings.Contains(out, "This session is on Yak") || len(calls) != 0 {
		t.Fatal(out, calls)
	}
}

func TestAPausedSessionStopsItsSubagentsAndTakesNoPrompt(t *testing.T) {
	r := newRig(t)
	in := Input{SessionID: sid, AgentID: "a1"}
	if PreToolUse(r.deps, in) != "" {
		t.Fatal("stopped a subagent without a pause")
	}
	if err := config.Pause(r.dir, sid, 4242); err != nil {
		t.Fatal(err)
	}
	var out struct {
		Continue           *bool
		HookSpecificOutput struct{ PermissionDecision, PermissionDecisionReason string }
	}
	if err := json.Unmarshal([]byte(PreToolUse(r.deps, in)), &out); err != nil {
		t.Fatal(err)
	}
	// Both are needed: continue alone lets the call run, and deny alone lets the subagent try something else.
	if out.Continue == nil || *out.Continue || out.HookSpecificOutput.PermissionDecision != "deny" || !strings.Contains(out.HookSpecificOutput.PermissionDecisionReason, session.PauseReason) {
		t.Fatalf("got %+v", out)
	}
	if PreToolUse(r.deps, Input{SessionID: sid}) != "" {
		t.Fatal("stopped the main session's own tool call")
	}
	if !strings.Contains(UserPromptSubmit(r.deps, Input{SessionID: sid}), "moving to Yak") {
		t.Fatal("a prompt went through during the pause")
	}

	r.deps.ProcessAlive = func(int) bool { return false }
	if PreToolUse(r.deps, in) != "" || UserPromptSubmit(r.deps, Input{SessionID: sid}) != "" {
		t.Fatal("a teleport that died still pauses the session")
	}
	config.Unpause(r.dir, sid)
	if _, err := os.Stat(filepath.Join(r.dir, "paused")); !os.IsNotExist(err) {
		t.Fatal("the folder that turns the hook on is still there")
	}
}
