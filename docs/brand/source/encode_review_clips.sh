#!/bin/sh
# Encodes the rendered frames of the review card for the web: WebM for Chrome and Firefox, HEVC with alpha for WebKit, and the last frame as a still.
# Usage: encode_review_clips.sh <frames_dir> <out_dir>   (needs macOS for the HEVC encoder)
set -e
frames=$1 out=$2
here=$(dirname "$0")
clean=$(mktemp -d)
trap 'rm -rf "$clean"' EXIT
mkdir -p "$out"
for clip in stamp gate only; do
  python3 "$here/clean_review_frames.py" "$frames/review_$clip" "$clean/$clip" 768
  ffmpeg -y -loglevel error -framerate 24 -i "$clean/$clip/%04d.png" -c:v libvpx-vp9 -pix_fmt yuva420p -crf 28 -b:v 0 \
    -auto-alt-ref 0 -deadline good -cpu-used 1 "$out/$clip.webm"
  ffmpeg -y -loglevel error -framerate 24 -i "$clean/$clip/%04d.png" -vf premultiply=inplace=1 -c:v hevc_videotoolbox -allow_sw 1 \
    -q:v 60 -alpha_quality 0.8 -tag:v hvc1 -pix_fmt bgra -movflags +faststart "$out/$clip.mp4"
  cwebp -quiet -q 84 -alpha_q 85 "$(ls "$clean/$clip"/*.png | tail -1)" -o "$out/$clip.webp"
  echo "encoded $clip"
done
