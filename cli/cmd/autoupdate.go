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
// `claude plugin marketplace add` wrote a yak source there. Every other value is kept as it is; the file is
// written as two-space JSON with sorted keys. Any problem leaves the file alone and prints the manual hint.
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
	if marketplaces["yak"], err = encodeJSON(yak, ""); err != nil {
		return false, err
	}
	if root["extraKnownMarketplaces"], err = encodeJSON(marketplaces, ""); err != nil {
		return false, err
	}
	out, err := encodeJSON(root, "  ")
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
	if _, err := tmp.Write(out); err != nil {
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

// encodeJSON writes value without escaping <, > and &, so hook commands and URLs in the settings stay readable.
func encodeJSON(value map[string]json.RawMessage, indent string) ([]byte, error) {
	var buffer bytes.Buffer
	encoder := json.NewEncoder(&buffer)
	encoder.SetEscapeHTML(false)
	encoder.SetIndent("", indent)
	if err := encoder.Encode(value); err != nil {
		return nil, err
	}
	return buffer.Bytes(), nil
}
