#!/usr/bin/env python3
"""Add breed photos to the quiz, sized for the web.

    python3 tools/breeds/import_photos.py <folder or .zip of breed-<id>.jpg files>
    python3 tools/breeds/import_photos.py --thumbs-only     # (re)make the thumbnails of every photo already in the quiz

Each photo becomes:
  public/quiz/assets/photos/breed-<id>.jpg          1000 x 750, for the quiz, the email, the dashboard and the plan page
  public/quiz/assets/photos/thumbs/breed-<id>.jpg   128 x 128, for the breed list and the small round photos in the quiz

The site finds the photos by file name (HomeController: breedPhotos), so nothing else needs changing.
The originals (1600 x 1200) are not kept in the repo: at about 470 KB each they would make every page that shows one slow.
"""
import io
import sys
import zipfile
from pathlib import Path

from PIL import Image, ImageOps

ROOT = Path(__file__).resolve().parents[2]
PHOTOS = ROOT / 'public/quiz/assets/photos'
THUMBS = PHOTOS / 'thumbs'
MAIN_SIZE = (1000, 750)
# The batch of 2026-12 (all generated the same way, dog small in the middle).
NEW = {line.split(',')[0] for line in (Path(__file__).parent / 'breed-photos.csv').read_text().splitlines()[1:]}
THUMB = 128


def save_main(im: Image.Image, out: Path) -> None:
    im = ImageOps.fit(im, MAIN_SIZE, Image.LANCZOS, centering=(0.5, 0.45))
    im.save(out, 'JPEG', quality=80, progressive=True, optimize=True)


def save_thumb(im: Image.Image, out: Path, tight: bool = True) -> None:
    # The dog stands in the middle of these photos with plenty of room around it, so the thumbnail is a
    # square of three quarters of the height, a little below the centre, to keep the dog big at 40 px.
    w, h = im.size
    side = int(h * 0.75) if tight else min(w, h)
    cx, cy = w * 0.5, h * (0.55 if tight else 0.5)
    left = int(min(max(cx - side / 2, 0), w - side))
    top = int(min(max(cy - side / 2, 0), h - side))
    im = im.crop((left, top, left + side, top + side)).resize((THUMB, THUMB), Image.LANCZOS)
    im.save(out, 'JPEG', quality=80, progressive=True, optimize=True)


def open_rgb(data: bytes) -> Image.Image:
    im = Image.open(io.BytesIO(data))
    im = ImageOps.exif_transpose(im)
    return im.convert('RGB')


def sources(arg: str):
    p = Path(arg)
    if p.suffix.lower() == '.zip':
        with zipfile.ZipFile(p) as z:
            for name in z.namelist():
                base = Path(name).name
                if base.startswith('breed-') and base.lower().endswith('.jpg'):
                    yield base, z.read(name)
    else:
        for f in sorted(p.glob('breed-*.jpg')):
            yield f.name, f.read_bytes()


def main() -> None:
    THUMBS.mkdir(parents=True, exist_ok=True)
    if sys.argv[1:] == ['--thumbs-only']:
        for f in sorted(PHOTOS.glob('*.jpg')):
            # The older photos (the first 26 breeds, sizes, activity) are framed closer already.
            save_thumb(open_rgb(f.read_bytes()), THUMBS / f.name, tight=f.name in NEW)
        print('thumbnails:', len(list(THUMBS.glob('*.jpg'))))
        return
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    n = 0
    for name, data in sources(sys.argv[1]):
        im = open_rgb(data)
        save_main(im, PHOTOS / name)
        save_thumb(im, THUMBS / name)
        n += 1
    print(f'added {n} photos')


if __name__ == '__main__':
    main()
