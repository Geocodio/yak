package teleport

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/config"
	"github.com/geocodio/yak/cli/internal/gitx"
	"github.com/geocodio/yak/cli/internal/gitx/testrepo"
	"github.com/geocodio/yak/cli/internal/session"
)

const (
	agentCall    = `{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"php artisan test"}}]}}` + "\n"
	agentStopped = `{"type":"user","message":{"content":[{"type":"tool_result","content":"` + session.PauseReason + `"}]}}` + "\n"
	agentAnswer  = `{"type":"user","message":{"content":"ok"}}` + "\n" + `{"type":"assistant","message":{"stop_reason":"end_turn","content":[{"type":"text","text":"Done"}]}}` + "\n"
)

// openSession puts the checkout on branch feat and makes the session look open in a running claude.
func openSession(t *testing.T, branch string) *harness {
	h := newHarness(t)
	if branch != "main" {
		h.local.Git("switch", "-q", "-c", branch)
	}
	h.writeTranscript(firstLine)
	h.writeFile("sessions/7.json", fmt.Sprintf(`{"pid":7,"sessionId":%q,"startedAt":%d}`, testSession, time.Now().Add(-time.Hour).UnixMilli()))
	return h
}

func (h *harness) writeFile(rel, content string) {
	h.t.Helper()
	path := filepath.Join(h.claudeDir, rel)
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		h.t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		h.t.Fatal(err)
	}
}

func (h *harness) agent(id, description, worktree string, isFinished bool, transcript string) {
	base := "projects/" + session.ProjectFolderName(h.cwd) + "/" + testSession + "/subagents/agent-" + id
	h.writeFile(base+".meta.json", fmt.Sprintf(`{"description":%q,"worktreePath":%q,"spawnDepth":1,"finished":%t}`, description, worktree, isFinished))
	h.writeFile(base+".jsonl", transcript)
}

// worktree makes a subagent worktree with one commit and one uncommitted file.
func (h *harness) worktree(id string) string {
	dir := filepath.Join(h.cwd, ".claude/worktrees/agent-"+id)
	h.local.Git("worktree", "add", "-q", dir, "-b", "worktree-agent-"+id)
	wt := gitx.Repo{Dir: dir}
	h.write(dir, "committed.txt", "one\n")
	for _, args := range [][]string{{"add", "-A"}, {"commit", "-qm", "half"}} {
		if _, err := wt.Run(args...); err != nil {
			h.t.Fatal(err)
		}
	}
	h.write(dir, "uncommitted.txt", "two\n")
	return dir
}

func (h *harness) write(dir, name, content string) {
	h.t.Helper()
	if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o644); err != nil {
		h.t.Fatal(err)
	}
}

func (h *harness) assertNotPaused() {
	h.t.Helper()
	if _, ok := config.PausedBy(h.deps.ConfigDir, testSession); ok {
		h.t.Fatal("the pause was not lifted")
	}
}

func TestUpPausesRunningSubagentsAndMovesThem(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Write tests", "", false, agentCall)
	h.agent("a2", "Read docs", "", false, agentCall)
	h.agent("a3", "Old work", "", true, agentAnswer)
	polls := 0
	h.deps.Sleep = func(time.Duration) {
		polls++
		if pid, ok := config.PausedBy(h.deps.ConfigDir, testSession); !ok || pid != os.Getpid() {
			t.Fatal("the hooks do not know about the pause")
		}
		if h.local.Git("log", "--oneline", "-1", "--format=%s") != "initial" || len(h.requests("POST /api/cli/v1/teleports")) != 0 {
			t.Fatal("something moved before the subagents stopped")
		}
		// The first ends by itself, the second is stopped by the hook. Both changed a file last.
		h.write(h.cwd, "late.txt", fmt.Sprint(polls))
		if polls == 1 {
			h.agent("a2", "Read docs", "", true, agentAnswer)
		} else {
			h.agent("a1", "Write tests", "", true, agentCall+agentStopped)
		}
	}
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	sent := h.srv.Completed(t, h.srv.LastTeleportID())
	if len(sent.Agents) != 1 || sent.Agents[0].ID != "a1" || sent.Agents[0].Description != "Write tests" || len(sent.Worktrees) != 0 {
		t.Fatalf("sent %+v", sent)
	}
	if got, _ := gitxRepo(h.origin).Run("show", "feat:late.txt"); got != "2" {
		t.Fatalf("late work %q did not travel", got)
	}
	out := h.out.String()
	for _, want := range []string{"Pausing 2 subagents...", "✓ Read docs finished", "✓ Paused Write tests", "1 subagent moved. Claude continues it on Yak:\n  Write tests"} {
		if !strings.Contains(out, want) {
			t.Fatalf("missing %q in:\n%s", want, out)
		}
	}
	h.assertNotPaused()
}

func TestUpMovesSubagentWorktreesWithoutASubmoduleLink(t *testing.T) {
	for _, branch := range []string{"feat", "main"} {
		t.Run(branch, func(t *testing.T) {
			h := openSession(t, branch)
			h.local.Git("branch", "merged")
			paused, ended := h.worktree("a1"), h.worktree("a2")
			merged := filepath.Join(h.cwd, ".claude/worktrees/agent-a3")
			h.local.Git("worktree", "add", "-q", merged, "merged")
			h.agent("a1", "Refactor", paused, true, agentCall+agentStopped)
			h.agent("a2", "Finished work", ended, true, agentAnswer)
			h.agent("a3", "Merged work", merged, true, agentAnswer)
			var refs string
			h.srv.OnRequest = nil
			h.srv.SlowCompleteForPolls(1)
			h.deps.Sleep = func(time.Duration) {
				refs, _ = gitxRepo(h.origin).Run("for-each-ref", "--format=%(refname) %(objectname)", "refs/yak")
			}
			res, err := h.up(PrepareOptions{Interactive: true})
			if err != nil {
				t.Fatal(err)
			}
			sent := h.srv.Completed(t, h.srv.LastTeleportID())
			if len(sent.Agents) != 1 || sent.Agents[0].ID != "a1" || len(sent.Worktrees) != 2 {
				t.Fatalf("sent %+v", sent)
			}
			for i, id := range []string{"a1", "a2"} {
				w := sent.Worktrees[i]
				if w.Path != ".claude/worktrees/agent-"+id || w.Branch != "worktree-agent-"+id || !strings.Contains(refs, "refs/yak/worktrees/"+w.Branch+" "+w.HeadSHA) {
					t.Fatalf("worktree %+v, refs %s", w, refs)
				}
				if files, _ := gitxRepo(h.origin).Run("ls-tree", "--name-only", w.HeadSHA); !strings.Contains(files, "committed.txt") || !strings.Contains(files, "uncommitted.txt") {
					t.Fatalf("%s travelled with %q", id, files)
				}
			}
			if tree, _ := gitxRepo(h.origin).Run("ls-tree", "-r", res.Branch); strings.Contains(tree, "160000") {
				t.Fatalf("a worktree became a submodule link:\n%s", tree)
			}
			if left := h.originRef("refs/yak/worktrees/worktree-agent-a1"); left != "" {
				t.Fatal("the ref of the worktree stayed on GitHub")
			}
			if heads, _ := gitxRepo(h.origin).Run("for-each-ref", "--format=%(refname)", "refs/heads"); strings.Contains(heads, "worktree-agent") {
				t.Fatalf("a branch appeared on GitHub: %s", heads)
			}
			if !strings.Contains(h.out.String(), "Not uploaded, still on this computer:\n  .claude/worktrees/agent-a3") {
				t.Fatal(h.out.String())
			}
		})
	}
}

func TestUpHasClaudeRestartASubagentWhoseWorktreeWasRemoved(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Refactor", "", true, agentCall+agentStopped)
	h.writeFile("projects/"+session.ProjectFolderName(h.cwd)+"/"+testSession+"/subagents/agent-a1.meta.json", `{"description":"Refactor","finished":true,"worktreeCleanlyRemoved":true}`)
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); len(sent.Agents) != 1 || !sent.Agents[0].Restart {
		t.Fatalf("sent %+v", sent)
	}
	if !strings.Contains(h.out.String(), "Refactor (starts again, in a new worktree)") {
		t.Fatal(h.out.String())
	}
}

func TestDownBringsBackTheWorkInSubagentWorktrees(t *testing.T) {
	h := newHarness(t)
	setup := h.setupDown(true)
	yak := testrepo.Clone(t, h.origin)
	yak.Git("switch", "-q", "yak/fix")
	var sent []api.SavedWorktree
	for _, id := range []string{"a1", "a2", "a3", "a4"} {
		branch := "worktree-agent-" + id
		h.local.Git("worktree", "add", "-q", filepath.Join(h.cwd, ".claude/worktrees/agent-"+id), "-b", branch)
		yak.Git("switch", "-q", "-c", "yak/fix-"+branch, setup.lastUp)
		if id == "a4" {
			if err := os.Symlink("../../../../outside", filepath.Join(yak.Dir, "escape")); err != nil {
				t.Fatal(err)
			}
			yak.Git("add", "escape")
		}
		head := yak.Commit(map[string]string{"yak-" + id + ".txt": "from yak\n"}, "in the worktree")
		yak.Git("push", "-q", "origin", "yak/fix-"+branch)
		sent = append(sent, api.SavedWorktree{MovedWorktree: api.MovedWorktree{Path: ".claude/worktrees/agent-" + id, Branch: branch, HeadSHA: head}, SavedBranch: "yak/fix-" + branch})
	}
	// The second got a commit here too, and the third is gone.
	second := gitx.Repo{Dir: filepath.Join(h.cwd, ".claude/worktrees/agent-a2")}
	if _, err := second.Run("commit", "--allow-empty", "-qm", "here"); err != nil {
		t.Fatal(err)
	}
	here, _ := second.Head()
	h.local.Git("worktree", "remove", ".claude/worktrees/agent-a3")
	setup.manifest.Worktrees = sent
	h.srv.ScriptDownStates(42, setup.manifest, "ready")

	if _, err := h.down(DownOptions{}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(h.cwd, ".claude/worktrees/agent-a1/yak-a1.txt")); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Lstat(filepath.Join(h.cwd, ".claude/worktrees/agent-a4/escape")); err == nil {
		t.Fatal("a symlink that leaves the worktree was written")
	}
	if head, _ := second.Head(); head != here {
		t.Fatal("the commit made here was moved away")
	}
	for _, want := range []string{
		"Updated the subagent worktree .claude/worktrees/agent-a1",
		"agent-a2 was not updated, because it has other changes here. Its work is on GitHub in the branch yak/fix-worktree-agent-a2.",
		"agent-a3 was not updated, because it is not on this computer.",
		"agent-a4 was not updated, because this computer cannot hold its files.",
	} {
		if !strings.Contains(h.out.String(), want) {
			t.Fatalf("missing %q in:\n%s", want, h.out)
		}
	}
}

func TestUpAsksWhetherClaudeStartedAfterASlowTeleport(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Write tests", "", true, agentCall+agentStopped)
	h.srv.SlowCompleteForPolls(1)
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if out := h.out.String(); !strings.Contains(out, "1 subagent moved. Claude continues it on Yak:") || strings.Contains(out, "did not confirm") {
		t.Fatal(out)
	}
}

func TestUpSaysWhenClaudeDidNotStartOnYak(t *testing.T) {
	for _, isSlow := range []bool{false, true} {
		h := openSession(t, "feat")
		h.agent("a1", "Write tests", "", true, agentCall+agentStopped)
		h.srv.NoFirstTurn = true
		if isSlow {
			h.srv.SlowCompleteForPolls(1)
		}
		if _, err := h.up(PrepareOptions{}); err != nil {
			t.Fatal(err)
		}
		if out := h.out.String(); !strings.Contains(out, "did not confirm that Claude started") || strings.Contains(out, "Claude continues it on Yak:") {
			t.Fatalf("slow %v:\n%s", isSlow, out)
		}
	}
}

func TestDownDoesNotCallACheckoutDirtyForASubagentWorktree(t *testing.T) {
	h := openSession(t, "feat")
	h.worktree("a1")
	head := h.local.Git("rev-parse", "HEAD")
	mode, err := chooseApplyMode(h.deps, gitxRepo(h.cwd), h.cwd, DownOptions{}, &api.LastTeleportUp{Branch: "feat", HeadSHA: head}, "feat", "k1")
	if err != nil || mode != "ff" {
		t.Fatalf("mode %q, err %v\n%s", mode, err, h.out)
	}
}

func TestUpLeavesPausedSubagentsOfARepoTheThreadOnlyReads(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Refactor", h.worktree("a1"), true, agentCall+agentStopped)
	h.agent("a2", "Read docs", "", true, agentCall+agentStopped)
	agents, _ := session.ReadAgents(h.projectDir(h.cwd), testSession, time.Time{})
	move, _ := sortAgents(agents)
	if err := move.commitWorktrees(h.deps, gitxRepo(h.cwd), PrepareOptions{Interactive: true}); err != nil {
		t.Fatal(err)
	}
	move.leaveWorktrees()
	move.report(h.deps, nil, nil)

	if moved := move.moved(); len(moved) != 1 || moved[0].ID != "a2" || len(move.worktreeRefs()) != 0 {
		t.Fatalf("moved %+v, refs %v", moved, move.worktreeRefs())
	}
	if out := h.out.String(); !strings.Contains(out, "Not moved, because the thread does not work in the repo of their worktrees: Refactor") || !strings.Contains(out, ".claude/worktrees/agent-a1 (the thread does not work in this repo)") {
		t.Fatal(out)
	}
}

func TestUpNeverPushesAWorktreeOfARepoTheThreadOnlyReads(t *testing.T) {
	h := openSession(t, "feat")
	h.srv.ContextRepo = "acme/widgets"
	h.agent("a1", "Refactor", h.worktree("a1"), true, agentCall+agentStopped)
	log := filepath.Join(t.TempDir(), "pushed")
	if err := os.WriteFile(filepath.Join(h.origin, "hooks/pre-receive"), []byte("#!/bin/sh\ncat >> "+log+"\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	_, _ = h.up(PrepareOptions{Interactive: true})
	if pushed, _ := os.ReadFile(log); len(pushed) != 0 {
		t.Fatalf("pushed %s", pushed)
	}
}

func TestUpWaitsForTheLastLinesOfAPausedSubagent(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Write tests", "", false, agentCall)
	polls := 0
	h.deps.Sleep = func(time.Duration) {
		if polls++; polls == 1 {
			h.agent("a1", "Write tests", "", true, agentCall)
		} else {
			h.agent("a1", "Write tests", "", true, agentCall+agentStopped)
		}
	}
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); polls != 2 || len(sent.Agents) != 1 || strings.Contains(h.out.String(), "Write tests finished") {
		t.Fatalf("%d polls, sent %+v\n%s", polls, sent, h.out)
	}
}

func TestUpWaitsUntilAnUnchangedWorktreeIsRemoved(t *testing.T) {
	h := openSession(t, "feat")
	dir := filepath.Join(h.cwd, ".claude/worktrees/agent-a1")
	h.local.Git("worktree", "add", "-q", dir, "-b", "worktree-agent-a1")
	h.agent("a1", "Refactor", dir, false, agentCall)
	polls := 0
	h.deps.Sleep = func(time.Duration) {
		switch polls++; polls {
		case 1: // finished, and Claude Code has not touched the worktree yet
			h.agent("a1", "Refactor", dir, true, agentCall+agentStopped)
		case 2: // half of the files are gone
			if err := os.Remove(filepath.Join(dir, "README.md")); err != nil {
				t.Fatal(err)
			}
		case 3: // .git can go before the rest does, while the checkout around it has changes
			h.write(dir, "rest.txt", "x")
			if err := os.Remove(filepath.Join(dir, ".git")); err != nil {
				t.Fatal(err)
			}
		case 4:
			if err := os.RemoveAll(dir); err != nil {
				t.Fatal(err)
			}
		}
	}
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); polls != 4 || len(sent.Agents) != 1 || !sent.Agents[0].Restart || len(sent.Worktrees) != 0 {
		t.Fatalf("%d polls, sent %+v", polls, sent)
	}
}

func TestUpGoesOnWhenThePausedWorktreeWasDeleted(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Refactor", filepath.Join(h.cwd, ".claude/worktrees/agent-a1"), true, agentCall+agentStopped)
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); len(sent.Agents) != 1 || !sent.Agents[0].Restart || len(sent.Worktrees) != 0 {
		t.Fatalf("sent %+v", sent)
	}
}

func TestUpLeavesNoWorktreeRefBehindUnseen(t *testing.T) {
	cases := map[string]struct {
		arrange  func(h *harness, stop context.CancelFunc)
		wantKept bool
	}{
		"Yak fails":        {func(h *harness, _ context.CancelFunc) { h.srv.FailNextComplete("sandbox_failed", "no") }, false},
		"the upload fails": {func(h *harness, _ context.CancelFunc) { h.srv.FailAppendsAfter(0, 500) }, false},
		"Ctrl-C while Yak works": {func(h *harness, stop context.CancelFunc) {
			h.srv.SlowCompleteForPolls(5)
			h.deps.Sleep = func(time.Duration) { stop() }
		}, true},
	}
	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			h := openSession(t, "feat")
			h.agent("a1", "Refactor", h.worktree("a1"), true, agentCall+agentStopped)
			ctx, stop := context.WithCancel(context.Background())
			defer stop()
			tc.arrange(h, stop)
			if _, err := Up(ctx, h.deps, UpInput{Cwd: h.cwd, SessionID: testSession, Options: PrepareOptions{Interactive: true}}); err == nil {
				t.Fatal("expected a failure")
			}
			const ref = "refs/yak/worktrees/worktree-agent-a1"
			if isKept := h.originRef(ref) != ""; isKept != tc.wantKept || strings.Contains(h.out.String(), "outside the branches: "+ref) != tc.wantKept {
				t.Fatalf("kept %v, output:\n%s", isKept, h.out)
			}
		})
	}
}

func TestUpContinuesPausedSubagentsAfterAFailedTeleport(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Write tests", "", false, agentCall)
	h.deps.Sleep = func(time.Duration) { h.agent("a1", "Write tests", "", true, agentCall+agentStopped) }
	h.srv.FailNextComplete("sandbox_failed", "the sandbox would not start")
	if _, err := h.up(PrepareOptions{}); err == nil {
		t.Fatal("expected a failure")
	}
	h.assertNotPaused()
	if !strings.Contains(h.out.String(), "1 subagent is paused: Write tests. Run yak teleport again to retry, or ask Claude to continue them here.") {
		t.Fatal(h.out.String())
	}
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); len(sent.Agents) != 1 {
		t.Fatalf("the second run forgot the paused subagent: %+v", sent)
	}
}

func TestUpMovesNothingWhenSubagentsCannotMove(t *testing.T) {
	launched := fmt.Sprintf(`{"type":"user","timestamp":%q,"toolUseResult":{"taskId":"w1","taskType":"local_workflow","workflowName":"review"}}`+"\n", time.Now().Format(time.RFC3339Nano))
	cases := map[string]struct {
		setup func(h *harness)
		want  string
	}{
		"busy for too long": {func(h *harness) { h.agent("a1", "Write tests", "", false, agentCall) }, "1 subagent is still busy after 2 minutes, so nothing was moved:\n  Write tests: php artisan test"},
		"old server": {func(h *harness) {
			h.agent("a1", "Write tests", "", false, agentCall)
			h.deps.Protocol = 1
		}, "this Yak is too old to continue subagents"},
		"workflow":                      {func(h *harness) { h.writeTranscript(firstLine + launched) }, "a workflow is still running"},
		"worktree outside the checkout": {func(h *harness) { h.agent("a1", "Refactor", t.TempDir(), true, agentCall+agentStopped) }, "the worktree of the subagent Refactor cannot move"},
	}
	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			h := openSession(t, "feat")
			tc.setup(h)
			h.write(h.cwd, "dirty.txt", "x")
			_, err := h.up(PrepareOptions{Interactive: true})
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("got %v", err)
			}
			if len(h.requests("POST /api/cli/v1/teleports")) != 0 || h.local.Git("log", "-1", "--format=%s") != "initial" {
				t.Fatal("something moved")
			}
			h.assertNotPaused()
		})
	}
}

func TestUpIgnoresUnfinishedSubagentsOfAClosedSession(t *testing.T) {
	h := openSession(t, "feat")
	h.agent("a1", "Write tests", "", false, agentCall)
	h.deps.ProcessAlive = func(int) bool { return false }
	if _, err := h.up(PrepareOptions{}); err != nil {
		t.Fatal(err)
	}
	if sent := h.srv.Completed(t, h.srv.LastTeleportID()); len(sent.Agents) != 0 || strings.Contains(h.out.String(), "Pausing") {
		t.Fatalf("sent %+v\n%s", sent, h.out)
	}
}
