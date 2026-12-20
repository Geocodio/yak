"""Cleans the frames of the review card: thins the floor shadow, fades it at the edges and scales.

Run: python3 clean_review_frames.py <frames_dir> <out_dir> <width>   (needs Pillow and numpy)
"""
import glob, os, sys
from PIL import Image
import numpy as np
from concurrent.futures import ThreadPoolExecutor
src,dst=sys.argv[1:3]; width=int(sys.argv[3]) if len(sys.argv)>3 else None; os.makedirs(dst,exist_ok=True)
def one(f):
    a=np.asarray(Image.open(f)).astype(float); h,w=a.shape[:2]; m=w*0.1
    y,x=np.mgrid[:h,:w]; d=np.minimum(np.minimum(x,w-1-x),np.minimum(y,h-1-y)); e=np.clip(d/m,0,1); e=e*e*(3-2*e)
    al=a[...,3]/255; s=np.clip((al-0.6)/0.38,0,1); s=s*s*(3-2*s); s=np.where(a[...,:3].max(-1)<70,s,1)
    a[...,3]=np.clip((al-0.09)/0.91,0,1)*(s+(1-s)*e*0.7)*255
    im=Image.fromarray(a.round().astype('uint8'))
    # Premultiplied while scaling, so no dark fringe forms at the edges.
    if width: im=im.convert('RGBa').resize((width,round(width*h/w/2)*2),Image.LANCZOS).convert('RGBA')
    im.save(dst+'/'+os.path.basename(f))
list(ThreadPoolExecutor(6).map(one,sorted(glob.glob(src+'/*.png'))))
