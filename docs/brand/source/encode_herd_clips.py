"""Encodes the herd of the Automations page: a still and an animated WebP with alpha for each yak.

Usage: python3 encode_herd_clips.py <frames_dir> <out_dir>   (needs Pillow and numpy)
WebP, because every browser plays it with transparency, and it needs no video element. A play runs once: the last frame is the rest pose."""
import glob
import os
import sys

import numpy
from PIL import Image

HERD = ["health", "campaigns", "user", "reliability", "team", "yak", "plain", "sleep"]


def feather(path):
    """Fades the contact shadow out before the edges of the picture and leaves the yak as it is."""
    pixels = numpy.asarray(Image.open(path).convert("RGBA"), dtype=numpy.float32) / 255
    height, width = pixels.shape[:2]
    y, x = numpy.mgrid[0:height, 0:width]
    edge = numpy.minimum(numpy.minimum(x, width - 1 - x) / (0.2 * width), numpy.minimum(y, height - 1 - y) / (0.1 * height)).clip(0, 1)
    is_shadow = (pixels[:, :, :3].max(axis=2) < 0.06) & (pixels[:, :, 3] < 0.97)
    alpha = pixels[:, :, 3]
    pixels[:, :, 3] = numpy.where(is_shadow, alpha * edge * edge * (3 - 2 * edge) * (alpha > 0.02), alpha)
    pixels[pixels[:, :, 3] == 0] = 0
    return Image.fromarray((pixels * 255 + 0.5).astype(numpy.uint8), "RGBA")


if __name__ == "__main__":
    source, out = sys.argv[1:3]
    os.makedirs(out, exist_ok=True)
    for name in HERD:
        frames = [feather(path) for path in sorted(glob.glob(os.path.join(source, f"herd_{name}", "*.png")))]
        frames[0].save(os.path.join(out, f"{name}.webp"), quality=86, method=6)
        frames[0].save(os.path.join(out, f"{name}-move.webp"), save_all=True, append_images=frames[1:], duration=1000 // 24, loop=1, quality=68, method=4)
        print(name, *(os.path.getsize(os.path.join(out, f"{name}{part}.webp")) // 1024 for part in ("", "-move")), "KB")
