package cmd

import (
	"bytes"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/config"
	"github.com/geocodio/yak/cli/internal/fakeyak"
	"github.com/geocodio/yak/cli/internal/gitx/testrepo"
	"github.com/geocodio/yak/cli/internal/session"
	"github.com/geocodio/yak/cli/internal/slash"
)

const cmdSession = "4f1c0c9e-7b53-4a52-9f7d-1c2b3a4d5e6f"

type teleportRig struct {
	*harness
	srv    *fakeyak.Server
	origin string
	local  *testrepo.Repo
}

// newTeleportRig signs in, creates a Yak repo with a pushed checkout on main, and writes a session transcript.
func newTeleportRig(t *testing.T) *teleportRig {
	t.Helper()
	for _, kv := range testrepo.Env {
		k, v, _ := strings.Cut(kv, "=")
		t.Setenv(k, v)
	}
	srv := fakeyak.New(t)
	h := newHarness(t, srv)
	origin := srv.AddRepoWithOrigin(t, "acme/widgets")
	local := testrepo.Clone(t, origin)
	local.Git("switch", "-q", "-c", "main")
	local.Commit(map[string]string{"README.md": "hi\n"}, "initial")
	local.Git("push", "-q", "-u", "origin", "main")
	cwd, _ := filepath.EvalSymlinks(local.Dir)
	h.ctx.Cwd = cwd

	tok := srv.AddDevice("work mac")
	if err := h.ctx.Keychain.Set(srv.URL(), tok.Token); err != nil {
		t.Fatal(err)
	}
	if err := (config.Config{BaseURL: srv.URL(), DeviceName: "work mac"}).Save(h.ctx.ConfigDir); err != nil {
		t.Fatal(err)
	}
	claude := t.TempDir()
	h.ctx.Env = func(k string) string {
		switch k {
		case "CLAUDE_CONFIG_DIR":
			return claude
		case "HOME":
			return t.TempDir()
		}
		return ""
	}
	transcript := filepath.Join(claude, "projects", session.ProjectFolderName(cwd), cmdSession+".jsonl")
	_ = os.MkdirAll(filepath.Dir(transcript), 0o755)
	_ = os.WriteFile(transcript, []byte(`{"type":"user","message":{"role":"user","content":"Fix it"}}`+"\n"), 0o644)
	return &teleportRig{harness: h, srv: srv, origin: origin, local: local}
}

// TestSlashTeleportPausesARunningSubagentThroughTheHook runs both hooks as Claude Code does.
func TestSlashTeleportPausesARunningSubagentThroughTheHook(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	claude := r.ctx.Env("CLAUDE_CONFIG_DIR")
	write := func(rel, content string) {
		t.Helper()
		path := filepath.Join(claude, rel)
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	agent := "projects/" + session.ProjectFolderName(r.ctx.Cwd) + "/" + cmdSession + "/subagents/agent-a1"
	const call = `{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"ls"}}]}}` + "\n"
	write("sessions/1.json", fmt.Sprintf(`{"pid":%d,"sessionId":%q,"startedAt":1000}`, os.Getpid(), cmdSession))
	write(agent+".meta.json", `{"description":"Write tests"}`)
	write(agent+".jsonl", call)

	r.ctx.Sleep = func(time.Duration) {
		var out bytes.Buffer
		hookRun := *r.ctx
		hookRun.Stdout, hookRun.Stdin = &out, strings.NewReader(fmt.Sprintf(`{"session_id":%q,"agent_id":"a1"}`, cmdSession))
		Run(&hookRun, []string{"hook", "pre-tool-use"})
		if !strings.Contains(out.String(), session.PauseReason) {
			t.Errorf("the hook let the subagent go on: %q", out.String())
		}
		write(agent+".jsonl", call+`{"type":"user","message":{"content":[{"type":"tool_result","content":"`+session.PauseReason+`"}]}}`+"\n")
		write(agent+".meta.json", `{"description":"Write tests","finished":true}`)
	}
	r.ctx.Stdin = strings.NewReader(fmt.Sprintf(`{"session_id":%q,"cwd":%q,"prompt":"/yak:yak teleport"}`, cmdSession, r.ctx.Cwd))
	Run(r.ctx, []string{"hook", "user-prompt-submit"})

	if sent := r.srv.Completed(t, r.srv.LastTeleportID()); len(sent.Agents) != 1 || sent.Agents[0].ID != "a1" {
		t.Fatalf("sent %+v\n%s", sent, r.out)
	}
}

func TestTeleportNoArgRunsUp(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	if code := Run(r.ctx, []string{"teleport", "--session", cmdSession}); code != 0 {
		t.Fatalf("exit %d: %s%s", code, r.out, r.errb)
	}
	if !strings.Contains(r.out.String(), "Yak has the thread. This session is now read-only.") {
		t.Fatal(r.out.String())
	}
	if _, ok := config.ReadMarker(r.ctx.ConfigDir, cmdSession); !ok {
		t.Fatal("no marker")
	}
}

func TestTeleportNumericRunsDown(t *testing.T) {
	r := newTeleportRig(t)
	r.srv.Threads[42] = &fakeyak.Thread{ID: 42, Title: "Other", Repo: "acme/other", OwnerSide: "yak"}
	code := Run(r.ctx, []string{"teleport", "42", "--stash"})
	if code != exitRefused || !strings.Contains(r.errb.String(), "Thread 42 is in acme/other") {
		t.Fatalf("exit %d: %s", code, r.errb)
	}
}

func TestTeleportRejectsBadThreadArg(t *testing.T) {
	for _, bad := range []string{"42abc", "-1", "4 2", "../x", "0", "042"} {
		r := newTeleportRig(t)
		before := len(r.srv.Requests())
		code := Run(r.ctx, []string{"teleport", bad})
		if code != exitUsage {
			t.Errorf("%q: exit %d", bad, code)
		}
		if len(r.srv.Requests()) != before {
			t.Errorf("%q: made a request", bad)
		}
		if !strings.Contains(r.errb.String(), "Usage: yak teleport") {
			t.Errorf("%q: no usage:\n%s", bad, r.errb)
		}
	}
}

func TestTeleportFlagsMayFollowTheThread(t *testing.T) {
	f, positional, err := parseTeleportArgs([]string{"42", "--worktree", "--add-dir", "a", "--add-dir=b", "--keep"})
	if err != nil || len(positional) != 1 || !f.worktree || !f.keep || len(f.addDirs) != 2 {
		t.Fatalf("%+v %v %v", f, positional, err)
	}
}

func TestNonTTYBringsDirtyChanges(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	r.local.Write("README.md", "dirty\n")
	r.local.Write("notes.md", "new\n")
	if code := Run(r.ctx, []string{"teleport", "--session", cmdSession}); code != 0 {
		t.Fatalf("exit %d: %s%s", code, r.out, r.errb)
	}
	if status := r.local.Git("status", "--porcelain"); strings.TrimSpace(status) != "" {
		t.Fatalf("changes left behind:\n%s", status)
	}
}

func TestExitCode3OnClash(t *testing.T) {
	r := newTeleportRig(t)
	// Case clashes are only refused where the checkout ignores case, as on macOS.
	r.local.Git("config", "core.ignorecase", "true")
	yak := testrepo.Clone(t, r.origin)
	tip := yak.Tip([]testrepo.Entry{{Path: "A.txt", Content: "a"}, {Path: "a.txt", Content: "b"}}, "")
	yak.Git("push", "-q", "origin", tip+":refs/heads/yak/fix")
	r.srv.Threads[42] = &fakeyak.Thread{ID: 42, Title: "Fix", Repo: "acme/widgets", Branch: "yak/fix", OwnerSide: "yak", Status: "open"}
	var manifest api.DownManifest
	manifest.Thread.ID, manifest.Thread.Slug = 42, "fix"
	manifest.Repos = []api.ManifestRepo{{Repo: "acme/widgets", Role: "primary", CloneURL: r.origin, Branch: "yak/fix", HeadSHA: tip}}
	manifest.Session.SessionID = cmdSession
	r.srv.ScriptDownStates(42, manifest, "ready")
	code := Run(r.ctx, []string{"teleport", "42"})
	if code != exitRefused {
		t.Fatalf("exit %d: %s%s", code, r.out, r.errb)
	}
	if reason, _ := r.srv.CancelInfo(r.srv.LastTeleportID()); reason != "clash" {
		t.Fatalf("cancel reason %q", reason)
	}
}

func TestSlashTeleportMessageBecomesMessageFlag(t *testing.T) {
	argv, err := slash.TeleportArgs(`teleport "fix x"`)
	if err != nil {
		t.Fatal(err)
	}
	f, positional, err := parseTeleportArgs(argv)
	if err != nil || f.message != "fix x" || len(positional) != 0 {
		t.Fatalf("message %q positional %v err %v", f.message, positional, err)
	}
}

func TestSlashTeleportTakesDefaultsWithoutPrompting(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	r.local.Write("README.md", "dirty\n")
	r.local.Write("notes.md", "new\n")
	r.ctx.Prompter = failingPrompter{t}
	if code := Run(r.ctx, []string{"slash-teleport", "teleport --session " + cmdSession}); code != 0 {
		t.Fatalf("exit %d: %s%s", code, r.out, r.errb)
	}
	if status := r.local.Git("status", "--porcelain"); strings.TrimSpace(status) != "" {
		t.Fatalf("changes left behind:\n%s", status)
	}
}

// writeNewerSession puts a second, more recently written session in the rig's project folder.
func writeNewerSession(t *testing.T, r *teleportRig) string {
	t.Helper()
	other := "9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d"
	transcript := filepath.Join(r.ctx.Env("CLAUDE_CONFIG_DIR"), "projects", session.ProjectFolderName(r.ctx.Cwd), other+".jsonl")
	if err := os.WriteFile(transcript, []byte(`{"type":"user","message":{"role":"user","content":"Other work"}}`+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	return other
}

func TestSlashTeleportMovesThePluginsSessionNotTheNewest(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	other := writeNewerSession(t, r)
	if code := Run(r.ctx, []string{"slash-teleport", "--session", cmdSession, ""}); code != 0 {
		t.Fatalf("exit %d: %s%s", code, r.out, r.errb)
	}
	if _, ok := config.ReadMarker(r.ctx.ConfigDir, cmdSession); !ok {
		t.Fatal("the plugin's session was not moved")
	}
	if _, ok := config.ReadMarker(r.ctx.ConfigDir, other); ok {
		t.Fatal("the newest session was moved")
	}
}

func TestSlashTeleportWithoutASessionIDNeverGuesses(t *testing.T) {
	r := newTeleportRig(t)
	r.local.Git("switch", "-q", "-c", "feat")
	other := writeNewerSession(t, r)
	if code := Run(r.ctx, []string{"slash-teleport", "--session", "", ""}); code == 0 {
		t.Fatalf("a teleport without a session id succeeded: %s", r.out)
	}
	output := r.out.String() + r.errb.String()
	if !strings.Contains(output, "Which session should move? Pass --session <id>.") || !strings.Contains(output, other) || !strings.Contains(output, cmdSession) {
		t.Fatalf("output does not name the recent sessions:\n%s", output)
	}
	for _, id := range []string{cmdSession, other} {
		if _, ok := config.ReadMarker(r.ctx.ConfigDir, id); ok {
			t.Fatalf("session %s was moved", id)
		}
	}
	if len(r.srv.Threads) != 0 {
		t.Fatal("Yak was asked to take a thread")
	}
}
