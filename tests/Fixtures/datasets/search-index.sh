#!/usr/bin/env bash
# Builds a small word index for every version of the documents that Yak asks for.
# YAK_DATA_VERSIONS is the complete list of wanted versions, separated by spaces, the default
# branch first (for example "main release-2"). It is empty when the repository has no version
# file: then only "main" is built.
# Set SOURCE_URL to a folder with one sub folder per version, each holding words.txt (the text to
# index) and stopwords.txt (words that stay out of the index).
#
# Result: $YAK_DATA_DIR/<version>/index.tsv, one line per word with its count, and a copy of
# stopwords.txt. A file is replaced only when it changed, and the folders of versions that are no
# longer wanted are removed.
set -euo pipefail

: "${SOURCE_URL:?set SOURCE_URL to the folder that holds the documents}"
: "${YAK_DATA_DIR:?}"

# Split on white space without expanding patterns such as "*". An empty list means the default branch.
read -r -d '' -a versions <<< "${YAK_DATA_VERSIONS:-}" || true
if [ "${#versions[@]}" -eq 0 ]; then
  versions=(main)
fi

# A version becomes a folder name, so it may not start with a dot or a hyphen or hold a slash.
for version in "${versions[@]}"; do
  if ! [[ $version =~ ^[A-Za-z0-9_][A-Za-z0-9._-]*$ ]]; then
    echo "refusing version '$version': use letters, digits, '.', '_' and '-', not starting with '.' or '-'" >&2
    exit 1
  fi
done

cd "$YAK_DATA_DIR"

# A run that was cut off leaves half-written files behind.
find . -name '*.partial' -type f -delete

# Moves a downloaded file into place unless it is the same as the file that is there.
replace_when_changed() {
  if [ -f "$2" ] && cmp -s "$1" "$2"; then
    rm -f "$1"
  else
    mv "$1" "$2"
  fi
}

for version in "${versions[@]}"; do
  mkdir -p "$version"
  curl --fail --silent --show-error "$SOURCE_URL/$version/stopwords.txt" --output "$version/stopwords.partial"
  curl --fail --silent --show-error "$SOURCE_URL/$version/words.txt" --output "$version/words.partial"
  tr -cs 'A-Za-z' '\n' < "$version/words.partial" | tr '[:upper:]' '[:lower:]' \
    | awk 'FILENAME == ARGV[1] { stop[$1]; next } $1 != "" && !($1 in stop) { count[$1]++ } END { for (word in count) print word "\t" count[word] }' \
      "$version/stopwords.partial" - \
    | LC_ALL=C sort > "$version/index.partial"
  rm -f "$version/words.partial"
  replace_when_changed "$version/stopwords.partial" "$version/stopwords.txt"
  replace_when_changed "$version/index.partial" "$version/index.tsv"
done

# Remove the versions that are no longer wanted.
for existing in *; do
  [ -d "$existing" ] || continue
  case " ${versions[*]} " in
    *" $existing "*) ;;
    *) rm -rf -- "$existing" ;;
  esac
done

echo "indexed: ${versions[*]}"
