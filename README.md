# Under 100KB

A WordPress plugin that scans the media library for images **over a size limit** (default: 100 KB) and compresses them **in place** until they fit — or get as close as physically possible.

## Why not a transformer / AI model?

Short answer: AI models don't make files smaller. Transformers are built to *understand* or *generate* images — they add size, not remove it. File-size reduction is pure signal-processing math, and the proven techniques are exactly what this plugin uses:

1. **Quality ladder** — re-encode the image at descending quality levels (82 → 22) and stop at the first result under the limit.
2. **Smart downscaling** — if quality alone isn't enough, progressively shrink dimensions (85% → 40%) and retry.
3. **Metadata stripping** — EXIF/ICC data is dropped for free savings.
4. **TinyPNG API (optional)** — for stubborn PNGs, where lossless formats can't be squeezed by local tools.

No GPUs, no API bills, no hallucinated pixels. It runs entirely on your server (or via TinyPNG if you prefer).

## Features

- 🔍 **Scan** the media library for JPEG/PNG/WebP attachments over the limit (configurable, default 100 KB).
- 🗜️ **Compress** in bulk from the admin page, with a live progress bar and per-image results.
- 🖼️ **Sub-sizes included** — generated thumbnails/medium/large of each processed image are compressed too, so every served size is under the limit (optional toggle).
- 🛡️ **Backups** — originals are copied to `uploads/iub-backups/` before overwriting; one-click **Restore** per image.
- ⚙️ **Engines** — Imagick (best), GD (fallback), TinyPNG API (optional, great for PNGs). Auto-detects what's installed.
- ⚡ **WP-CLI** support for server-side batch runs.
- 🌐 No external services required by default.

## Requirements

- WordPress 5.8+, PHP 7.4+
- At least one of: **Imagick**, **GD** (almost always present), or a free **TinyPNG** API key.

## Installation

1. Upload the `img-under-100kb` folder to `wp-content/plugins/` (or upload the zip via *Plugins → Add New*).
2. Activate **Under 100KB**.
3. Go to the **Under 100KB** menu in wp-admin.

## Usage

### Admin UI

1. Open **Under 100KB** in the admin menu.
2. Click **Scan media library** — every image over the limit is listed with its size and dimensions.
3. Select the images you want (all selected by default) and click **Compress selected**.
4. Watch the progress bar; each row shows the new size (✓ green) or why it failed (red).
5. Anything compressed can be reverted with the **Restore** link on its row.

### Settings

| Setting | Default | What it does |
|---|---|---|
| Size limit (KB) | `100` | Threshold for "too big". |
| Compression engine | Auto | Auto tries Imagick → GD → TinyPNG. |
| TinyPNG API key | — | Optional; best for PNGs. Free at [tinypng.com/developers](https://tinypng.com/developers). |
| Backup originals | on | Copies originals to `uploads/iub-backups/`. |
| Compress thumbnails too | on | Also compresses generated sub-sizes of each processed image. |
| Max dimension (px) | `0` (off) | Optional hard cap on width/height. |

### WP-CLI

```bash
# List oversized images
wp iub scan

# Compress them all
wp iub compress

# Custom limit
wp iub compress --limit=80
```

## Honest limitations

- **Physics wins sometimes.** A 6000×4000 photo cannot look good at 100 KB. The plugin will downscale it as far as needed; if it's *still* over the limit after downscaling to 40%, the row is flagged **"still over"** instead of silently destroying the image. That flag is the honest response — it tells you the truth rather than pretending it fit.
- **GIFs are skipped** (animated formats would lose animation when re-encoded by GD).
- **Sub-sizes are handled.** With "Compress thumbnails too" on (default), every generated sub-size of a processed image (thumbnail, medium, large, …) is also brought under the limit — so *"all served sizes are under the limit"* is an honest claim, not a caveat. Turn it off if you'd rather keep sub-size originals.
- **Orphaned files** (images in `uploads/` with no attachment record) are not scanned — only real media-library attachments.
- Compressing is destructive by design (that's the point), which is why backups + restore exist. Keep backups enabled on production sites.

## How compression actually works (per engine)

- **Imagick** — strips metadata, flattens transparency onto white for JPEG, walks the quality ladder, then LANCZOS downscaling steps. Highest quality output.
- **GD** — same strategy with `imagejpeg`/`imagewebp` quality parameters. PNGs are lossless in GD, so only level-9 compression and downscaling apply (use TinyPNG for PNGs).
- **TinyPNG** — uploads the file to the TinyPNG API and swaps in the returned, aggressively-optimized file.

## License

GPL-2.0-or-later