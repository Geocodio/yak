"""Shared look of the herd: the six yaks of the Automations page, each with the outfit of one kind of work.

Every herd clip starts and ends in the same rest pose, so its first frame is the still picture and a play ends where it began."""
import math

import bmesh
import bpy

import cursor_yak as yak
from mascot_clips import keys, material

FRAMES = 52
CAMERA = {"look_at": (0, 0, 45.5), "direction": (0.42, -1.0, 0.24), "height": 66.0}


def paint(obj, colour, roughness=0.5):
    obj.data.set_sharp_from_angle(angle=math.radians(35))
    obj.data.polygons.foreach_set("use_smooth", [True] * len(obj.data.polygons))
    obj.data.materials.clear()
    obj.data.materials.append(material(f"herd_{obj.name}", yak.COLOURS[colour] if isinstance(colour, str) else colour, roughness=roughness))
    return obj


def tube(name, rings, colours=None, closed=False):
    """A skin over a list of vertex rings. `colours` gives the material index of each ring's band."""
    bm = bmesh.new()
    loops = [[bm.verts.new(point) for point in ring] for ring in rings]
    pairs = list(zip(loops, loops[1:])) + ([(loops[-1], loops[0])] if closed else [])
    for index, (near, far) in enumerate(pairs):
        for k in range(len(near)):
            face = bm.faces.new((near[k], near[(k + 1) % len(near)], far[(k + 1) % len(near)], far[k]))
            face.material_index = colours[index] if colours else 0
            face.smooth = True
    if not closed:
        bm.faces.new(list(reversed(loops[0])))
        bm.faces.new(loops[-1])
    bmesh.ops.recalc_face_normals(bm, faces=bm.faces)
    return yak.object_from_bmesh(name, bm)


def circle(radius, z, segments=64):
    return [(radius * math.cos(2 * math.pi * k / segments), radius * math.sin(2 * math.pi * k / segments), z) for k in range(segments)]


def pulse(t, start, length, height=1.0):
    """A smooth bump from 0 to height and back."""
    return height * keys(t, [(start, 0), (start + length / 2, 1), (start + length, 0)])


def place(parts, matrix):
    for part in parts:
        part.matrix_world = matrix
