"""Nothing else is missing, so the yak drops in next to the lever and opens the barrier."""
from clips import review_barrier as f
FRAMES, CAMERA = 82, f.CAMERA
def setup(rig):
    f.build_gate(rig)
def animate(rig, frame):
    t = frame / 24
    f.open_gate(rig, t - 0.2, hop=105 * (1 - (t / 0.26) ** 2) if t < 0.26 else 0)
