# Source for the README header

`plate.html` is the source of `docs/header.png`, the plate at the top of the
main README.

It is **rendered** rather than shipped as SVG because it uses **Rajdhani**, and
an SVG referenced from a markdown file cannot load a webfont: GitHub renders it
through `<img>`, where external resources are blocked. A PNG carries the
typeface with it.

To re-render, put the Rajdhani `woff2` files (weights 400, 600 and 700) in
`fonts/` beside this file, where they are not committed, and capture the plate
at twice the scale:

```bash
msedge --headless --disable-gpu --force-device-scale-factor=2 \
  --hide-scrollbars --allow-file-access-from-files --window-size=940,250 \
  --screenshot=../header.png file:///absolute/path/to/plate.html
```

The figure on the right is the result of `examples/parallel-requests.php`: how
many of the writes of eight requests sent at once the session holds afterwards.

## The diagrams

`docs/parallel.svg`, `docs/document.svg` and `docs/locks.svg` are drawn by hand
as SVG and rendered to the PNG beside each, for the same reason: they load
Rajdhani from `fonts/` here. The bars of `parallel.svg` are the answers of the
run the README quotes; a red bar is a request whose item the basket lost.

```bash
msedge --headless --disable-gpu --force-device-scale-factor=2 \
  --hide-scrollbars --allow-file-access-from-files --window-size=760,474 \
  --screenshot=../parallel.png file:///absolute/path/to/docs/parallel.svg
```

The window is the size of the SVG: 760 x 474 for `parallel`, 760 x 400 for
`document`, 760 x 470 for `locks`.
