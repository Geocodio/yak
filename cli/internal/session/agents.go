package session

import (
	"bufio"
	"bytes"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"
)

// PauseReason is what a subagent reads when a teleport stops it. It stays in the transcript, which is how a later
// run knows that the subagent, which Claude Code marks finished, still has work left.
const PauseReason = "This session is moving to Yak. Stop here"

// Agent is one subagent of a session, as Claude Code records it in <sid>/subagents.
type Agent struct {
	ID             string
	Description    string
	WorktreePath   string
	WorktreeBranch string
	// WorktreeRemoved means Claude Code removed its worktree, because it stopped before its first change.
	WorktreeRemoved bool
	// Running means the claude that has the session open still works on it.
	Running bool
	// Paused means a teleport stopped it, or stopped a subagent it waits for, and nothing continued it since.
	Paused bool
	// HasAnswered means its transcript ends with its final answer.
	HasAnswered bool
	// LastCall is the command or tool it ran last.
	LastCall string

	parentID string
	depth    int
}

// Label is how a person recognises the subagent.
func (a Agent) Label() string {
	if a.Description != "" {
		return a.Description
	}
	return a.ID
}

// Is reports whether b is the same subagent, read at another time.
func (a Agent) Is(b Agent) bool { return a.ID == b.ID }

// LiveSince returns when the running claude that has the session open was started, or the zero time when none has.
func LiveSince(claudeConfigDir, sessionID string, isAlive func(pid int) bool) time.Time {
	var since time.Time
	files, _ := filepath.Glob(filepath.Join(claudeConfigDir, "sessions", "*.json"))
	for _, file := range files {
		var row struct {
			PID       int    `json:"pid"`
			SessionID string `json:"sessionId"`
			StartedAt int64  `json:"startedAt"`
		}
		b, err := os.ReadFile(file)
		if err != nil || json.Unmarshal(b, &row) != nil || row.SessionID != sessionID || row.PID <= 0 || !isAlive(row.PID) {
			continue
		}
		if started := time.UnixMilli(row.StartedAt); started.After(since) {
			since = started
		}
	}
	return since
}

// ReadAgents lists the subagents of a session and the names of the workflows that still run. A subagent whose files
// cannot be read is left out. liveSince is the start of the claude that has the session open; what an earlier one
// left unfinished does not run, and with the zero time nothing does.
func ReadAgents(projectDir, sessionID string, liveSince time.Time) (agents []Agent, workflows []string) {
	ended, launched := taskEvents(filepath.Join(projectDir, sessionID+".jsonl"))
	metas, _ := filepath.Glob(filepath.Join(projectDir, sessionID, subagentsDir, "agent-*.meta.json"))
	for _, path := range metas {
		var meta struct {
			Description    string `json:"description"`
			WorktreePath   string `json:"worktreePath"`
			WorktreeBranch string `json:"worktreeBranch"`
			Removed        bool   `json:"worktreeCleanlyRemoved"`
			Finished       bool   `json:"finished"`
			ParentAgentID  string `json:"parentAgentId"`
			SpawnDepth     int    `json:"spawnDepth"`
		}
		b, err := os.ReadFile(path)
		if err != nil || json.Unmarshal(b, &meta) != nil {
			continue
		}
		transcript := strings.TrimSuffix(path, ".meta.json") + ".jsonl"
		info, err := os.Stat(transcript)
		if err != nil {
			continue
		}
		id := strings.TrimSuffix(strings.TrimPrefix(filepath.Base(path), "agent-"), ".meta.json")
		a := Agent{ID: id, Description: oneLine(meta.Description), WorktreePath: meta.WorktreePath, WorktreeBranch: meta.WorktreeBranch, WorktreeRemoved: meta.Removed, parentID: meta.ParentAgentID, depth: meta.SpawnDepth}
		// A stopped subagent is not marked finished: its last notification is newer than its last line.
		const slack = 2 * time.Second
		a.Running = !meta.Finished && isLive(info.ModTime(), liveSince) && ended[id].Add(slack).Before(info.ModTime())
		a.Paused, a.HasAnswered, a.LastCall = readTail(transcript)
		agents = append(agents, a)
	}
	// Parents come first, so they are listed and continued before the subagents they started.
	sort.SliceStable(agents, func(i, j int) bool { return agents[i].depth < agents[j].depth })
	runningChild, pausedChild := map[string]bool{}, map[string]bool{}
	for i := len(agents) - 1; i >= 0; i-- {
		a := &agents[i]
		// Claude Code before 2.1.301 never marks a subagent finished. One that answered still runs while it waits for
		// a subagent of its own.
		a.Running = a.Running && (!a.HasAnswered || runningChild[a.ID])
		a.Paused = !a.Running && (a.Paused || pausedChild[a.ID])
		runningChild[a.parentID] = runningChild[a.parentID] || a.Running
		pausedChild[a.parentID] = pausedChild[a.parentID] || a.Paused
	}
	for _, w := range launched {
		if isLive(w.at, liveSince) && !ended[w.id].After(w.at) {
			workflows = append(workflows, w.name)
		}
	}
	return agents, workflows
}

func isLive(at, liveSince time.Time) bool { return !liveSince.IsZero() && !at.Before(liveSince) }

type launchedWorkflow struct {
	id, name string
	at       time.Time
}

var taskIDPattern = regexp.MustCompile(`<task-id>([A-Za-z0-9_-]+)</task-id>`)

// taskEvents reads the transcript for the last time each background task reported back, and for launched workflows.
func taskEvents(path string) (ended map[string]time.Time, workflows []launchedWorkflow) {
	ended = map[string]time.Time{}
	f, err := os.Open(path)
	if err != nil {
		return ended, nil
	}
	defer f.Close()
	reader := bufio.NewReader(f)
	for {
		line, err := reader.ReadBytes('\n')
		if bytes.Contains(line, []byte("<task-id>")) || bytes.Contains(line, []byte("local_workflow")) {
			var row struct {
				Type       string          `json:"type"`
				Operation  string          `json:"operation"`
				Content    json.RawMessage `json:"content"`
				Timestamp  time.Time       `json:"timestamp"`
				ToolResult json.RawMessage `json:"toolUseResult"`
			}
			if json.Unmarshal(line, &row) == nil {
				var text string
				if row.Type == "queue-operation" && row.Operation == "enqueue" && json.Unmarshal(row.Content, &text) == nil {
					if m := taskIDPattern.FindStringSubmatch(text); m != nil {
						ended[m[1]] = row.Timestamp
					}
				}
				var result struct {
					TaskID   string `json:"taskId"`
					TaskType string `json:"taskType"`
					Name     string `json:"workflowName"`
				}
				if json.Unmarshal(row.ToolResult, &result) == nil && result.TaskType == "local_workflow" && result.TaskID != "" {
					workflows = append(workflows, launchedWorkflow{result.TaskID, oneLine(result.Name), row.Timestamp})
				}
			}
		}
		if err != nil {
			return ended, workflows
		}
	}
}

// readTail reads the end of a subagent's transcript: whether PauseReason ended its work and nothing continued it
// since, whether it ends with the subagent's final answer, and which call it made last.
func readTail(path string) (isPaused, hasAnswered bool, lastCall string) {
	f, err := os.Open(path)
	if err != nil {
		return false, false, ""
	}
	defer f.Close()
	const tail = 1 << 20
	if info, err := f.Stat(); err == nil && info.Size() > tail {
		_, _ = f.Seek(-tail, io.SeekEnd)
	}
	reader := bufio.NewReader(f)
	for {
		line, err := reader.ReadBytes('\n')
		var row struct {
			Type    string `json:"type"`
			Message struct {
				Content    json.RawMessage `json:"content"`
				StopReason string          `json:"stop_reason"`
			} `json:"message"`
		}
		_ = json.Unmarshal(line, &row)
		if row.Type == "user" || row.Type == "assistant" {
			hasAnswered = row.Type == "assistant" && row.Message.StopReason == "end_turn"
		}
		switch {
		case row.Type == "user" && bytes.Contains(row.Message.Content, []byte(PauseReason)):
			isPaused = true
		// Only a new message continues it: the result of a parallel call can land after the refused one.
		case row.Type == "user" && !bytes.Contains(row.Message.Content, []byte(`"tool_result"`)) && !bytes.Contains(row.Message.Content, []byte("<task-notification>")):
			isPaused = false
		case row.Type == "assistant":
			var blocks []struct {
				Type  string `json:"type"`
				Name  string `json:"name"`
				Input struct {
					Command string `json:"command"`
				} `json:"input"`
			}
			_ = json.Unmarshal(row.Message.Content, &blocks)
			for _, block := range blocks {
				if block.Type != "tool_use" {
					continue
				}
				if lastCall = oneLine(block.Input.Command); lastCall == "" {
					lastCall = block.Name
				}
			}
		}
		if err != nil {
			return isPaused, hasAnswered, lastCall
		}
	}
}

func oneLine(text string) string { return strings.Join(strings.Fields(text), " ") }
