#!/usr/bin/env bash
# Builds a small word index for the main documents and for every extra version Yak asks for.
# YAK_DATA_VERSIONS holds the extra versions, separated by spaces (for example branch names).
# Set SOURCE_URL to a folder with one sub folder per version, each holding words.txt.
#
# Result: $YAK_DATA_DIR/<version>/index.tsv, one line per word with its count. An index is replaced
# only when it changed, and the folders of versions that are no longer wanted are removed.
set -eu

: "${SOURCE_URL:?set SOURCE_URL to the folder that holds the documents}"
: "${YAK_DATA_DIR:?}"

versions="main ${YAK_DATA_VERSIONS:-}"

cd "$YAK_DATA_DIR"

# A run that was cut off leaves half-written files behind.
find . -name '*.partial' -type f -delete

for version in $versions; do
  mkdir -p "$version"
  curl --fail --silent --show-error "$SOURCE_URL/$version/words.txt" --output "$version/words.partial"
  tr -cs 'A-Za-z' '\n' < "$version/words.partial" | tr '[:upper:]' '[:lower:]' | LC_ALL=C sort | uniq -c \
    | awk '{ print $2 "\t" $1 }' > "$version/index.partial"
  rm -f "$version/words.partial"
  if [ -f "$version/index.tsv" ] && cmp -s "$version/index.tsv" "$version/index.partial"; then
    rm -f "$version/index.partial"
  else
    mv "$version/index.partial" "$version/index.tsv"
  fi
done

# Remove the versions that are no longer wanted.
for existing in *; do
  [ -d "$existing" ] || continue
  case " $versions " in
    *" $existing "*) ;;
    *) rm -rf -- "$existing" ;;
  esac
done

echo "indexed: $versions"
