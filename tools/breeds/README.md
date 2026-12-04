# Quiz breeds

The quiz offers every FCI-recognised breed (fci.be/en/nomenclature, December 2026), 376 in all:

- 26 hand-written breeds with their own fact and photo, in `public/quiz/content.<locale>.js`
- 350 more from the `.tsv` files here, built into `public/quiz/breeds.<locale>.js` by `build.py`

A few breeds are split where the sizes or coats differ a lot: Belgian Shepherd (4), German Spitz
(4 + Pomeranian), Dachshund (3), Poodle (4).

Each `.tsv` row: id, English, Lithuanian, Ukrainian, Polish name, adult kg min, kg max, energy 1–5,
country, purpose, search nicknames. The fact on the breed card is built from the country and the
purpose, plus the activity line for the energy level. After editing, run:

    python3 tools/breeds/build.py

## Photos

`breed-photos.csv` lists every new breed with the photo file it needs (`breed-<id>.jpg`). Put the
photos in `public/quiz/assets/photos/` and deploy: the quiz uses a breed's own photo as soon as the
file is there. Until then it shows the photo for the dog's size (`mixed-<size>.jpg`). Square JPGs
work best (the quiz shows them in a circle), like the existing `breed-*.jpg`.

The quiz email uses the app's photo for new breeds (the first 26 are on the Shopify CDN).

The breed names in Lithuanian, Ukrainian and Polish, and the weights, are worth a review by someone
who knows the breeds, like the rest of the quiz's breed facts.
