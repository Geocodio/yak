{!! '#!/bin/sh' !!}{{-- PHP drops a literal shebang on the first line of a compiled view, so it is printed. --}}
{{-- Claude Code keeps each plugin version in its own cache directory
     (~/.claude/plugins/cache/<marketplace>/<plugin>/<version>/) and removes the old one after an
     update, and it only puts a plugin's bin/ on the PATH of its own Bash tool. So ~/.local/bin/yak
     is a small wrapper that looks up the newest installed plugin launcher each time it runs,
     instead of a symlink into a versioned directory. The plugin directory in use at install time
     (CLAUDE_CONFIG_DIR may point away from ~/.claude) is written into the wrapper. --}}
set -eu

yak_url={!! $quotedInstanceUrl !!}
marketplace={!! $quotedMarketplace !!}

say() {
  printf '==> %s\n' "$1"
}

if ! command -v claude >/dev/null 2>&1; then
  echo "Claude Code is not installed. Install it first: https://code.claude.com/docs/en/setup" >&2
  exit 1
fi

say "Adding the Yak marketplace"
claude plugin marketplace add "$marketplace"

say "Turning on auto-update for the Yak plugin"
settings_file=${CLAUDE_CONFIG_DIR:-$HOME/.claude}/settings.json
auto_update_on() {
  [ -f "$settings_file" ] || return 1
  settings_tmp=$(mktemp "$settings_file.XXXXXX") || return 1
  if ! cp -p "$settings_file" "$settings_tmp" || ! set_auto_update "$settings_tmp"; then
    rm -f "$settings_tmp"
    return 1
  fi
  mv "$settings_tmp" "$settings_file"
}
set_auto_update() {
  # JavaScript for Automation on macOS (python3 there can be a stub that opens an install prompt), python3 elsewhere.
  # Both keep the key order and write two-space JSON, as Claude Code does.
  if command -v osascript >/dev/null 2>&1; then
    osascript -l JavaScript - "$1" >/dev/null 2>&1 <<'JXA'
function run(argv) {
  ObjC.import('Foundation');
  const path = argv[0];
  const text = $.NSString.stringWithContentsOfFileEncodingError(path, $.NSUTF8StringEncoding, null);
  if (text.isNil()) { throw new Error('unreadable'); }
  const settings = JSON.parse(text.js);
  const entry = (settings.extraKnownMarketplaces || {}).yak;
  if (!entry || !entry.source) { throw new Error('no yak source'); }
  entry.autoUpdate = true;
  if (!$(JSON.stringify(settings, null, 2) + '\n').writeToFileAtomicallyEncodingError(path, false, $.NSUTF8StringEncoding, null)) { throw new Error('unwritable'); }
}
JXA
  elif command -v python3 >/dev/null 2>&1; then
    python3 - "$1" >/dev/null 2>&1 <<'PY'
import json, sys
path = sys.argv[1]
with open(path) as handle:
    settings = json.load(handle)
entry = settings["extraKnownMarketplaces"]["yak"]
if "source" not in entry:
    sys.exit(1)
entry["autoUpdate"] = True
with open(path, "w") as handle:
    json.dump(settings, handle, indent=2)
    handle.write("\n")
PY
  else
    false
  fi
}
auto_update_on || echo "Turn on auto-update in Claude Code: /plugin, Marketplaces, yak."

say "Installing the Yak plugin"
claude plugin install yak@yak

say "Putting yak on your PATH at ~/.local/bin/yak"
mkdir -p "$HOME/.local/bin"
plugin_root=${CLAUDE_CODE_PLUGIN_CACHE_DIR:-${CLAUDE_CONFIG_DIR:-$HOME/.claude}/plugins}
{
  printf '#!/bin/sh\n'
  printf 'root=%s\n' "$(printf '%s' "$plugin_root" | sed "s/'/'\\\\''/g; s/^/'/; s/\$/'/")"
  cat <<'WRAPPER'
newline='
'
IFS=$newline
for version_dir in $(ls -dt "$root"/cache/yak/yak/*/ 2>/dev/null); do
  [ -e "${version_dir}.orphaned_at" ] && continue
  [ -x "${version_dir}bin/yak" ] && exec "${version_dir}bin/yak" "$@"
done
echo "The Yak plugin is not installed. Run: claude plugin install yak@yak" >&2
exit 1
WRAPPER
} > "$HOME/.local/bin/yak"
chmod +x "$HOME/.local/bin/yak"

case ":$PATH:" in
  *":$HOME/.local/bin:"*) ;;
  *)
    # shellcheck disable=SC2016
    say 'Add ~/.local/bin to your PATH: export PATH="$HOME/.local/bin:$PATH"'
    PATH="$HOME/.local/bin:$PATH"
    ;;
esac

say "Signing in to $yak_url"
yak login --url "$yak_url"
