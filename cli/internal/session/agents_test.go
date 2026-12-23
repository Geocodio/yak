package session

import (
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"testing"
	"time"
)

func TestReadAgentsTellsRunningPausedAndEndedApart(t *testing.T) {
	dir := t.TempDir()
	started := time.Date(2026, 11, 13, 9, 0, 0, 0, time.UTC)
	write := func(rel, content string, at time.Time) {
		t.Helper()
		path := filepath.Join(dir, rel)
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
		if err := os.Chtimes(path, at, at); err != nil {
			t.Fatal(err)
		}
	}
	const (
		call    = `{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"go  test ./..."}}]}}` + "\n"
		result  = `{"type":"user","message":{"content":[{"type":"tool_result","content":"ok"}]}}` + "\n"
		stopped = `{"type":"user","message":{"content":[{"type":"tool_result","content":"PreToolUse:Bash hook error: ` + PauseReason + `; more"}]}}` + "\n"
		more    = `{"type":"user","message":{"content":"Continue where you stopped."}}` + "\n"
		answer  = `{"type":"assistant","message":{"stop_reason":"end_turn","content":[{"type":"text","text":"Done"}]}}` + "\n"
		report  = `{"type":"user","message":{"content":"<task-notification>child stopped</task-notification>"}}` + "\n" + `{"type":"assistant","message":{"content":[{"type":"text","text":"My child stopped"}]}}` + "\n"
	)
	agent := func(id, meta, transcript string, at time.Time) {
		write(testSID+"/subagents/agent-"+id+".meta.json", fmt.Sprintf(`{"description":%q%s}`, id, meta), at)
		write(testSID+"/subagents/agent-"+id+".jsonl", transcript, at)
	}
	now := started.Add(time.Minute)
	agent("running", `,"spawnDepth":1`, result+call, now)
	agent("finished", `,"spawnDepth":1,"finished":true`, call+result, now)
	agent("answered", `,"spawnDepth":1`, call+result+answer, now)
	agent("awaiting", `,"spawnDepth":1`, call+result+answer, now)
	agent("busychild", `,"spawnDepth":2,"parentAgentId":"awaiting"`, call, now)
	agent("earlier", `,"spawnDepth":1`, call, started.Add(-time.Hour))
	agent("killed", `,"spawnDepth":1`, call, now)
	agent("resumed", `,"spawnDepth":1`, call, now.Add(time.Minute))
	agent("paused", `,"spawnDepth":1,"finished":true`, call+stopped, now)
	agent("parallel", `,"spawnDepth":1,"finished":true`, call+call+stopped+result, now)
	agent("continued", `,"spawnDepth":1,"finished":true`, call+stopped+more+result, now)
	agent("notified", `,"spawnDepth":1,"finished":true`, call+stopped+report, now)
	agent("child", `,"spawnDepth":2,"finished":true,"parentAgentId":"waiting"`, call+stopped, now)
	agent("waiting", `,"spawnDepth":1,"finished":true`, call+result+report, now)
	write(testSID+"/subagents/agent-broken.meta.json", "{", now)
	notification := func(id string, at time.Time) string {
		return fmt.Sprintf(`{"type":"queue-operation","operation":"enqueue","timestamp":%q,"content":"<task-notification>\n<task-id>%s</task-id>"}`+"\n", at.Format(time.RFC3339Nano), id)
	}
	launch := func(id, name string, at time.Time) string {
		return fmt.Sprintf(`{"type":"user","timestamp":%q,"toolUseResult":{"taskId":%q,"taskType":"local_workflow","workflowName":%q}}`+"\n", at.Format(time.RFC3339Nano), id, name)
	}
	write(testSID+".jsonl", notification("killed", now)+notification("resumed", now)+launch("w0", "old", started.Add(-time.Hour))+launch("w1", "review", now)+launch("w2", "done", now)+notification("w2", now.Add(time.Second)), now)

	split := func(since time.Time) (running, paused, workflows []string) {
		agents, workflows := ReadAgents(dir, testSID, since)
		for _, a := range agents {
			if a.Running {
				running = append(running, a.ID)
			}
			if a.Paused {
				paused = append(paused, a.ID)
			}
			if a.ID == "running" && a.LastCall != "go test ./..." {
				t.Errorf("last call %q", a.LastCall)
			}
		}
		return running, paused, workflows
	}
	running, paused, workflows := split(started)
	if !reflect.DeepEqual(running, []string{"awaiting", "resumed", "running", "busychild"}) || !reflect.DeepEqual(paused, []string{"notified", "parallel", "paused", "waiting", "child"}) || !reflect.DeepEqual(workflows, []string{"review"}) {
		t.Fatalf("running %v, paused %v, workflows %v", running, paused, workflows)
	}
	if running, _, workflows := split(time.Time{}); running != nil || workflows != nil {
		t.Fatalf("no claude has the session open, yet %v and %v run", running, workflows)
	}
}

func TestLiveSinceNeedsALiveProcessForThisSession(t *testing.T) {
	dir := t.TempDir()
	if err := os.MkdirAll(filepath.Join(dir, "sessions"), 0o755); err != nil {
		t.Fatal(err)
	}
	for name, body := range map[string]string{
		"1.json": `{"pid":1,"sessionId":"` + testSID + `","startedAt":1000}`, "2.json": `{"pid":2,"sessionId":"` + testSID + `","startedAt":9000}`,
		"3.json": `{"pid":3,"sessionId":"other","startedAt":5000}`, "4.json": `nonsense`,
	} {
		if err := os.WriteFile(filepath.Join(dir, "sessions", name), []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if got := LiveSince(dir, testSID, func(pid int) bool { return pid != 2 }); !got.Equal(time.UnixMilli(1000)) {
		t.Fatalf("got %v", got)
	}
	if got := LiveSince(dir, testSID, func(int) bool { return false }); !got.IsZero() {
		t.Fatalf("got %v", got)
	}
}
