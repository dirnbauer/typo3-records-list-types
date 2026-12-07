# Canvas view: demo page

A stand-in for the backend while the canvas view is developed and reviewed.
The pages show the real templates, stylesheet and scripts of the canvas view
with fixture data; nothing in this directory ships with the extension.

| File | What it is |
|---|---|
| `index.html` | All-tables canvas: five tables, 59 cards in every state, 78 relations, a "+22 more" card, a table without matches, a table narrowed by the other filter provider, and saved positions for seven of the nine categories. |
| `single.html` | Single-table canvas: the filter panel above the surface and the pagination. |
| `empty.html` | A page without records: the notice of the other views instead of a surface. |
| `render.php` | Generates the pages. See "How the pages are made". |
| `stubs/`, `demo.js` | Stand-ins for the `@typo3/*` modules and for the server. |
| `demo.css` | Fallback for the backend tokens when `vendor/` is missing. |
| `demo-page.css` | The page around the canvas. |

## Serving it

The pages load the stylesheet and the icons of the TYPO3 backend from
`vendor/`, so install the dependencies once, then serve the **repository
root** (the pages use paths relative to it) with any static server:

```sh
composer install
python3 -m http.server 8765 --bind 127.0.0.1
# http://127.0.0.1:8765/Build/Development/canvas-demo/index.html
```

Opening the file directly (`file://`) does not work: browsers do not load ES
modules from there. Without `vendor/` the page still runs with the fallback
tokens of `demo.css`, but without icons.

`?scheme=dark` or `?scheme=light` sets the colour scheme like the backend
does; the button in the header switches it.

## How the pages are made

`index.html`, `single.html` and `empty.html` are not written by hand. `render.php` runs
`Resources/Private/Templates/CanvasView.html` and its partials through
standalone Fluid with the fixture data in the script, so the markup is what
the backend will emit for the same data. Four view helpers need a running
TYPO3 and have stand-ins in the script that produce the same HTML:
`f:translate` (labels from the XLIFF catalogs, ICU arguments), `core:icon`
(sprite markup of the core icon API), `f:sanitize.html` and `f:format.crop`.

```sh
php Build/Development/canvas-demo/render.php                # index.html, single.html, empty.html
php Build/Development/canvas-demo/render.php --check        # exits 1 when they are out of date
php Build/Development/canvas-demo/render.php --language=de  # index.de.html, single.de.html (not committed)
php Build/Development/canvas-demo/render.php --perf         # perf.html: 300 cards, 600 links (not committed)
```

Run it again after every change to the templates, the partials or the
labels. The fixture is the data contract between the PHP side and the
template in one place: `Fixture::variables()` and `Fixture::zone()` show
every key the template reads.

## What the stand-ins do

- **Server** (`stubs/ajax-request.js`): answers save and reset with
  `{success: true}` after a short delay and keeps the saved arrangement for
  the lifetime of the browser tab, so "arrange, reload, it is still there"
  can be tried. Every request is listed at the bottom of the page. The
  checkbox there lets the next requests fail the way the backend reports an
  error.
- **Record actions**: the page loads the real `GridViewActions.js`. Hide and
  unhide are answered by the stand-in; edit, delete, info, history, copy and
  cut show what the backend would do.
- **Core elements** (`stubs/elements.js`): the contextual edit trigger and the
  localization button are defined 150 ms late on purpose. In the backend the
  canvas script can run before these elements are upgraded, and it has to
  take them out of the tab order again afterwards.

From the browser console, `document.querySelector('[data-canvas]').canvasView`
is the running instance and `canvasDemo` the state of the stand-ins
(`canvasDemo.log`, `canvasDemo.failing`, `canvasDemo.latency`).
