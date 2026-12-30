# Drawing the yak

This is how the animated yak is built, and how to make a new one that belongs to the same family. `yak-studio.html` shows everything here in pictures and lets you pose it.

This is the only yak of the product: the favicon, the app icons, the avatars, the logo, the pages, email, pull requests and the docs. The 3D models and renders in `docs/brand` stay for 3D prints. The one-colour marks stay for print in one ink.

## Two yaks for two jobs

- **The quiet one is for the interface.** It is only the head, as in the logo. It has no eyes, no arms and no gestures. While Yak works, the head rocks, its hair moves in a wave and three dots jump between its horns, so a person sees it from the corner of the eye. With reduced motion the dots stand still. At rest a breeze goes through it every 6 to 13 seconds, and a tap makes it swing. That is all. Use it where the yak stays on screen: `new Yak(svg, {quiet: true})`. Add `still: true` beside text: then no breeze goes through it, and it moves only when you call `play`. The review card in a thread uses this one, as the clasp of a thread of wool.
- **The full one is for pictures.** Empty states, the changelog, a finished job, stickers. It may wave and wear a hat.

Do not put the full one in a corner of the screen where it watches people work. It then feels like an office assistant from 1997.

In the product, also when it is the full one:

- Its eyes stay under the fringe. It never looks at a person, waves or smiles. The sunglasses of the sign-in page and the shaved half of the yak that improves Yak are the only exceptions.
- It moves only when something happened or when somebody points at it, and once. Then it stands still. The blow-dry goes on for as long as Yak is updating: there it is the loading indicator.
- What people see many times a day tells them something, and takes less than half a second.

## Never redraw the yak

There is one yak, in `yak.js`. A variation is a pose plus one thing it wears or holds. If you copy the drawing and change it, the two drift apart.

## The character

- It hides its eyes under its fringe. Cap down means calm or busy. Cap up means it looks at something.
- It is helpful and a little clumsy. It never looks angry, sad for long, or clever at your cost.
- It says things with its body: cap, horns, arms and posture. It has no mouth and no eyebrows, so do not add them.

## Proportions

The drawing is 52 wide and 90 high. The feet stand on y 0, the middle is x 0, and up is negative.

| Part | Size and place |
| --- | --- |
| Body | 36 wide, y -56 to -9, corners 5 |
| Feet | 14 wide, 15 high, corners 4.2 |
| Arms | 7.8 thick with round ends, shoulders at x ±18, y -28.4 |
| Cap | 40 wide, y -57.5 to -35, corners 6.5 |
| Fringe | 5 strands of different length, round tips of 2.75 |
| Horns | From the brand mark. Rust on its right (your left), sage on the other side. Never swapped |
| Eyes | Dark circles, radius 6.1, at x ±8.6, y -35.4 |
| Muzzle | 18 by 10.6, y -26 to -15.4 |

## Colours

Each colour has three steps: light, base and deep.

| Name | Light | Base | Deep | For |
| --- | --- | --- | --- | --- |
| slate | `#8ba7be` | `#7f9cb4` | `#6c8aa3` | Body |
| cream | `#f6eed9` | `#efe4c9` | `#d6c6a0` | Cap and fringe |
| rust | `#d97a4e` | `#c4643a` | `#b25730` | Its right horn, accents |
| sage | `#95b271` | `#7f9a5e` | `#6f8a50` | Its left horn, accents |
| peach | `#f8c7a6` | `#e3976b` | `#d98a5e` | Muzzle, blush |
| ink | `#4d6273` | `#2f3a42` | `#24303a` | Eyes, dark things |
| paper | `#ffffff` | `#f3efe6` | `#ddd6c8` | Light in the eyes, light things |
| gold | `#f3c766` | `#e0a63c` | `#bd8426` | Things only |
| red | `#d9594c` | `#b93a30` | `#972c24` | Things only |

Slate, cream, rust, sage and peach belong to the yak. Gold and red are only for things. The drawing tool refuses every other colour.

## Light

1. Light comes from the top left.
2. Each large shape goes from its light step at the top to its deep step at the bottom. Write `fill="gold~"`. Lines have one colour, such as `stroke="gold.deep"`.
3. Each large shape has one short highlight near the top left: a round line of 1.1 to 1.7.
4. The cap throws a soft shadow on the body. The rig does this.
5. No outlines, no blur, no texture, no glow.

## Poses

| Joint | Rest | Range | What it does |
| --- | --- | --- | --- |
| `capY` | 0 | -20 to 0.5 | Peek -10, look -14.5, catch -20 |
| `capR` | 0 | -8 to 8 | Tilts the cap |
| `lean` | 0 | -8 to 8 | Tilts the whole yak |
| `squash` | 1 | 0.78 to 1.28 | Wider and lower, or the other way. The volume stays the same |
| `hornL`, `hornR` | 0 | -26 to 26 | Horns that hang mean trouble or sleep |
| `armL`, `armR` | 0 | 0 to 160 | 0 hangs, 44 shrugs, 150 is up |
| `lookX`, `lookY` | 0 | -3 to 3 | Where it looks. A negative `lookY` is up |
| `smile` | 0 | 0 to 1 | Happy eyes and a blush |

Smile, look and things on the face need a cap at -10 or higher up.

## Where things go

Things on the `cap` move with it. Draw them as if the cap is down: its top is at y -57.5.

A thing in a hand starts at 0,0, the middle of the hand. The hand moves with the arm:

| `armR` | 10 | 45 | 70 | 90 | 110 | 130 | 150 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Hand at | 21, -17 | 27, -21 | 30, -26 | 30, -30 | 29, -34 | 26, -37 | 23, -39 |

For `armL`, x is negative. The horns reach from x 12 to 24, up to y -72, and rise with the cap. Between arm 100 and 160, tall things meet the horn unless they tilt outwards.

The picture shows x -50 to 50 and y -106 to 6. Beside a hand at x 30 there is room for 20 more.

## Movement

- Everything moves on springs, never on fixed curves, so a new mood starts from where the last one was.
- Order of a move: get ready, move, land, settle. A hop crouches first.
- Heavy things lead and light things follow. The cap stops, then the hair swings on.
- When it stretches it gets thinner. When it lands it gets wider.
- Nothing moves without a reason. When nothing happens it stands still and uses no processor time.
- People who ask for less motion get the pose without the movement. The rig does this.

## Make a new variation

1. Pick one idea that reads in a silhouette, and one mood or moment it is for.
2. Add an entry to `variations.js`:

   ```js
   'cone': {title: 'Closed', use: 'Maintenance', pose: {armL: 20, armR: 20},
     parts: [{on: 'cap', svg: '<path d="M-8 -57L0 -78L8 -57Z" fill="rust~"/>'}]}
   ```

3. Choose where it goes: `back`, `face`, `body`, `cap`, `handL`, `handR` or `front`. In a hand, 0,0 is the hand itself. The thing does not turn with the arm; tilt it yourself with `<g transform="rotate(12)">`. End with `<circle cx="0" cy=".5" r="3.9" fill="slate~"/>`, so the hand closes around it.
4. Draw it: `node draw.mjs cone out/`
5. Look at it: `node draw.mjs sheet out/` makes a page with every variation, large and small, on light and dark. The dashed line is the edge of the picture. If you cannot tell what it is when it is small, make it simpler and bigger.
6. Check it: `node draw.mjs check`

`node draw.mjs all out/` draws every mood and variation. Do not commit the `out` folder.

### Before it is done

- [ ] It has one thing, two at most. A clipboard with its ticks, or a net with its bug, is one thing.
- [ ] Both horns are visible and have the right colours.
- [ ] The thing sits on the yak: it touches the cap or the hand, and nothing shows through.
- [ ] Nothing covers an eye, the muzzle or a horn, and nothing crosses the edge of the picture.
- [ ] The lines are 1 or thicker.
- [ ] It works on a light and on a dark background.
- [ ] The check passes.

### Ask an agent for one

> Read yak-guide.md and variations.js. Add a variation "NAME" for MOMENT. Use one thing. Do not change yak.js. Draw it with draw.mjs, look at the sheet, and correct it until every point under "Before it is done" is true. Show me both sizes next to the calm yak.

Do not use an image generator for the final drawing. It makes a slightly different yak each time. A sketch for the idea is fine.

## The files

| File | What it is |
| --- | --- |
| `yak.js` | The yak: drawing, joints, springs, moods and moves. No dependencies |
| `variations.js` | Poses and things |
| `blowDry.js` | The move of the `blow-dry` variation, for as long as Yak itself is updating. The card on open pages and the update page that Caddy serves both use it |
| `draw.mjs` | Draws SVG files and checks the rules. Needs only Node |
| `assets.mjs` | Draws every picture that the product uses, from this one drawing: icons, avatars, logos, share cards, the sign-in video, the sleeping loop, the artwork of the macOS and iOS apps, and `markArtwork.ts` |
| `reference/` | The seven moods as they must look. The check compares against them |
| `yak-studio.html` | Pose, dress and download the yak. It reads `yak.js` and `variations.js` |

On a page:

```js
const yak = new Yak(document.querySelector('svg'));
yak.mood({working: true});           // near, up, working, fresh, bad, asleep, catching
yak.play('hop');                     // hop, shake, gulp
yak.look(2, -1);
yak.dress(YAK_VARIATIONS['hard-hat'].parts);
```

After a change of `yak.js` or of a variation that a picture uses, draw them all again from the root of the repository and commit the result:

```sh
node docs/brand/character/assets.mjs
```

The automations page needs no pictures: it draws its yaks live from `variations.js`. Their moves are in `resources/js/components/automations/herdMoves.ts`.

## How the first ones were made

Nobody used a drawing program or an image generator. An agent wrote the shapes as SVG by hand, as coordinates, and took the horns and the proportions from the brand mark. The movement is a small physics program in JavaScript. To judge a move, it drew the same move at twelve moments next to each other, looked at the picture in a browser, and changed the numbers until it was right. The poses come from the printed desk buddy and the clips in the brand kit.
