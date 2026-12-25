package config

import (
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

const pauseDir = "paused"

// Pause makes the hooks stop the subagents of a session at their next step. It holds only while the process with
// this id lives, so a teleport that dies never leaves a session stuck.
func Pause(dir, sessionID string, pid int) error {
	path, err := sessionFile(dir, pauseDir, sessionID, "")
	if err != nil {
		return err
	}
	return writePrivate(path, []byte(strconv.Itoa(pid)))
}

// PausedBy returns the process that paused the session.
func PausedBy(dir, sessionID string) (pid int, ok bool) {
	path, err := sessionFile(dir, pauseDir, sessionID, "")
	if err != nil {
		return 0, false
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return 0, false
	}
	pid, err = strconv.Atoi(strings.TrimSpace(string(b)))
	return pid, err == nil && pid > 0
}

// Unpause lifts the pause. The empty folder goes too: the plugin starts yak for a tool call only while it exists.
func Unpause(dir, sessionID string) {
	if path, err := sessionFile(dir, pauseDir, sessionID, ""); err == nil {
		_ = os.Remove(path)
		_ = os.Remove(filepath.Dir(path))
	}
}
