#!/usr/bin/env bash
# Format check, the project rules and the tests of Yak Quick. Runs from any directory, fails on warnings.
set -u
cd "$(dirname "$0")/.."

failed=0
targets=(App Sources)

for folder in App Sources Tests App/Resources/Localizable.xcstrings; do
    [ -e "$folder" ] || { echo "missing: $folder"; exit 1; }
done

fail() {
    echo "rule broken: $1"
    failed=1
}

check() {
    local pattern="$1" label="$2" skipped="${3:-}" hits
    hits=$(grep -rnF --include='*.swift' ${skipped:+--exclude="$skipped"} "$pattern" "${targets[@]}" 2>/dev/null || true)
    if [ -n "$hits" ]; then
        echo "$hits"
        fail "$label"
    fi
}

swift format lint --strict --recursive App Sources Tests Package.swift || failed=1

check 'print(' 'print('
check 'NSLog(' 'NSLog('
# The debug renderer draws the message for an address that starts with http; it never sends it.
check 'http://' 'http://' StateRenderer.swift

ats_hits=$(grep -rn 'NSAllowsArbitraryLoads' "${targets[@]}" project.yml 2>/dev/null || true)
if [ -n "$ats_hits" ]; then
    echo "$ats_hits"
    fail 'NSAllowsArbitraryLoads'
fi

# Copy has no em dash, in the code, the catalog, the project and the notes.
dash_hits=$(grep -rn $'\xe2\x80\x94' App Sources Tests scripts project.yml Package.swift README.md Config.example.xcconfig 2>/dev/null || true)
if [ -n "$dash_hits" ]; then
    echo "$dash_hits"
    fail 'em dash'
fi

# Every string the app shows is in the catalog, and the catalog reads. A call may run over several lines. A string
# with an interpolation is looked up by its key: %lld for a number and %@ for a text.
catalog=App/Resources/Localizable.xcstrings
if ! python3 - "$catalog" <<'PY'
import glob, json, re, sys
keys = set(json.load(open(sys.argv[1]))["strings"])
calls = (
    r'\b(?:LocalizedStringResource|String\(\s*localized:|Text|Button|Label|Toggle|Window|Section|MenuBarExtra|Menu|Picker|TextField|NSMenuItem\(title:)'
    r'|\.(?:help|accessibilityLabel|navigationTitle)'
)
start = re.compile(r'(?:' + calls + r')\(?\s*"')

def literal_at(text, quote):
    """The pieces of the string literal whose opening quote is at `quote`: text and interpolated expressions."""
    pieces, current, index = [], "", quote + 1
    while index < len(text):
        char = text[index]
        if char == '"':
            return pieces + [current]
        if char == "\\" and text[index + 1] == "(":
            depth, end = 1, index + 2
            while depth:
                if text[end] == '"':
                    end = text.index('"', end + 1)
                elif text[end] == "(":
                    depth += 1
                elif text[end] == ")":
                    depth -= 1
                end += 1
            pieces += [current, ("expression", text[index + 2:end - 1])]
            current, index = "", end
            continue
        current += text[index:index + 2] if char == "\\" else char
        index += 2 if char == "\\" else 1
    return None

# What an interpolation prints as: a number is %lld and a text is %@. The kind is read from the expression; an
# expression that says neither may be either.
def specifiers(expression):
    if re.search(r'\.count\b|\b(?:count|number|maximum|minutes|hours|days|seconds|\$0)\b|^\w*[Cc]ount$', expression):
        return ["%lld"]
    if re.search(r'joined|name|\[\d\]|label|hotkey|host|code', expression):
        return ["%@"]
    return ["%lld", "%@"]

def is_known(pieces):
    texts = [piece for piece in pieces if isinstance(piece, str)]
    if len(texts) == len(pieces):
        return "".join(texts) in keys
    pattern = "".join(
        re.escape(piece) if isinstance(piece, str) else "(?:" + "|".join(re.escape(x) for x in specifiers(piece[1])) + ")"
        for piece in pieces)
    return any(re.fullmatch(pattern, key) for key in keys)

missing = []
for path in glob.glob("App/**/*.swift", recursive=True) + glob.glob("Sources/**/*.swift", recursive=True):
    text = open(path).read()
    for match in start.finditer(text):
        pieces = literal_at(text, match.end() - 1)
        if pieces is not None and not is_known(pieces):
            line = text.count("\n", 0, match.start()) + 1
            shown = "".join(piece if isinstance(piece, str) else "%@" for piece in pieces)
            missing.append(f"{path}:{line}: {shown}")
for entry in missing:
    print(entry)
sys.exit(1 if missing else 0)
PY
then
    fail 'a string is not in Localizable.xcstrings'
fi

swift test -Xswiftc -warnings-as-errors || failed=1

exit "$failed"
