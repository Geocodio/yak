package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"

	"github.com/geocodio/yak/cli/internal/session"
)

const autoUpdateHint = "Turn on auto-update for the Yak plugin in Claude Code: /plugin, Marketplaces, yak."

// enablePluginAutoUpdate sets extraKnownMarketplaces.yak.autoUpdate in Claude's settings.json when
// `claude plugin marketplace add` wrote a yak source there. Other values are kept byte for byte.
// Any problem leaves the file alone and prints the manual hint.
func enablePluginAutoUpdate(ctx *Context, claudeConfigDirSetting string) {
	path := filepath.Join(session.ClaudeConfigDir(ctx.Env, homeDir(ctx), claudeConfigDirSetting), "settings.json")
	changed, err := setYakAutoUpdate(path)
	switch {
	case err != nil:
		fmt.Fprintln(ctx.Stdout, autoUpdateHint)
	case changed:
		fmt.Fprintln(ctx.Stdout, "Auto-update is on for the Yak plugin.")
	}
}

func setYakAutoUpdate(path string) (changed bool, err error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return false, err
	}
	var root, marketplaces, yak map[string]json.RawMessage
	if err := json.Unmarshal(raw, &root); err != nil {
		return false, err
	}
	if err := json.Unmarshal(root["extraKnownMarketplaces"], &marketplaces); err != nil {
		return false, err
	}
	if err := json.Unmarshal(marketplaces["yak"], &yak); err != nil {
		return false, err
	}
	if _, ok := yak["source"]; !ok {
		return false, fmt.Errorf("no yak marketplace source")
	}
	if bytes.Equal(yak["autoUpdate"], []byte("true")) {
		return false, nil
	}
	yak["autoUpdate"] = json.RawMessage("true")
	for _, level := range []struct {
		parent map[string]json.RawMessage
		key    string
		child  map[string]json.RawMessage
	}{{marketplaces, "yak", yak}, {root, "extraKnownMarketplaces", marketplaces}} {
		if level.parent[level.key], err = json.Marshal(level.child); err != nil {
			return false, err
		}
	}
	out, err := json.MarshalIndent(root, "", "  ")
	if err != nil {
		return false, err
	}
	info, err := os.Stat(path)
	if err != nil {
		return false, err
	}
	tmp, err := os.CreateTemp(filepath.Dir(path), ".settings-*.json")
	if err != nil {
		return false, err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(append(out, '\n')); err != nil {
		tmp.Close()
		return false, err
	}
	if err := tmp.Close(); err != nil {
		return false, err
	}
	if err := os.Chmod(tmp.Name(), info.Mode().Perm()); err != nil {
		return false, err
	}
	return true, os.Rename(tmp.Name(), path)
}
