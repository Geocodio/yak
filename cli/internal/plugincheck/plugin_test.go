package plugincheck

import (
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"

	"github.com/geocodio/yak/cli/internal/version"
)

const pluginDir = "../../../plugin"

func readJSON(t *testing.T, rel string, into any) {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(pluginDir, rel))
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(b, into); err != nil {
		t.Fatalf("%s: %v", rel, err)
	}
}

func TestPluginFilesAreValidAndConsistent(t *testing.T) {
	var manifest struct{ Name, Version string }
	readJSON(t, ".claude-plugin/plugin.json", &manifest)
	if manifest.Name != "yak" || manifest.Version != version.Version {
		t.Fatalf("manifest %+v, want yak %s", manifest, version.Version)
	}

	var hooks struct {
		Hooks map[string][]struct {
			Matcher string
			Hooks   []struct {
				Command string
				Timeout int
			}
		}
	}
	readJSON(t, "hooks/hooks.json", &hooks)
	const yak = `"${CLAUDE_PLUGIN_ROOT}/bin/yak" hook `
	want := map[string]string{
		"SessionStart": yak + "session-start", "UserPromptSubmit": yak + "user-prompt-submit",
		// This hook runs for every tool call, so it starts yak only while a teleport pauses a session.
		"PreToolUse": `[ ! -d "${YAK_HOME:-${XDG_CONFIG_HOME:-$HOME/.config}/yak}/paused" ] || ` + yak + "pre-tool-use",
	}
	// Teleport runs inside the UserPromptSubmit hook, so it gets the long timeout.
	timeouts := map[string]int{"SessionStart": 5, "UserPromptSubmit": 900, "PreToolUse": 5}
	if len(hooks.Hooks) != len(want) {
		t.Fatalf("hook events %v", hooks.Hooks)
	}
	for event, command := range want {
		groups := hooks.Hooks[event]
		if len(groups) != 1 || len(groups[0].Hooks) != 1 {
			t.Fatalf("%s: %+v", event, groups)
		}
		h := groups[0].Hooks[0]
		if h.Command != command || h.Timeout != timeouts[event] {
			t.Errorf("%s: %+v", event, h)
		}
	}
	if hooks.Hooks["SessionStart"][0].Matcher != "resume" {
		t.Error("SessionStart matcher must be resume")
	}

	var mcp struct {
		McpServers map[string]struct {
			Command string
			Args    []string
		}
	}
	readJSON(t, ".mcp.json", &mcp)
	srv := mcp.McpServers["yak"]
	if srv.Command != "${CLAUDE_PLUGIN_ROOT}/bin/yak" || len(srv.Args) != 1 || srv.Args[0] != "mcp" {
		t.Fatalf("mcp %+v", srv)
	}

	cmdMd, err := os.ReadFile(filepath.Join(pluginDir, "commands/yak.md"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(cmdMd), "description: Teleport this session to Yak") ||
		!strings.Contains(string(cmdMd), `"${CLAUDE_PLUGIN_ROOT}/bin/yak" slash-teleport`) {
		t.Errorf("command file: %s", cmdMd)
	}
	// Teleport moves the person's session away, so only the person may start it. Without this line Claude Code
	// loads the command by itself for requests such as "create a Yak thread".
	if !strings.Contains(string(cmdMd), "\ndisable-model-invocation: true\n") {
		t.Errorf("Claude can run the teleport command by itself: %s", cmdMd)
	}

	banned := regexp.MustCompile("(?i)lap" + "top")
	err = filepath.Walk(pluginDir, func(path string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() {
			return err
		}
		b, _ := os.ReadFile(path)
		if strings.Contains(string(b), "\u2014") || banned.Match(b) {
			t.Errorf("%s contains an em dash or the word laptop", path)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}
