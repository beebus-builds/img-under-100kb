# Changelog

All notable changes to **Under 100KB** are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] — 2026-12-17

### Added
- Compresses WordPress sub-sizes (thumbnail, medium, large, …) of every processed
  image, so **every served size** ends up under the limit — not just the full-size file.
- New **"Compress thumbnails too"** setting (enabled by default).

### Changed
- Refactored engine dispatch into a shared `run_engine()` used by both full-size files
  and sub-sizes.
- Clearer, more honest **"still over the limit"** reporting for images that physically
  can't fit (instead of silently over-compressing them).

## [1.0.0] — 2026-12-17

### Added
- Initial release.
- **Scan** the media library for JPEG/PNG/WebP attachments over a configurable size
  limit (default 100 KB).
- **Compress in place** with Imagick, GD, or the TinyPNG API (auto-detected, graceful
  fallback).
- Compression strategy: metadata stripping → descending quality ladder → smart
  downscaling.
- **Backups** of every original to `uploads/iub-backups/` with one-click **restore**.
- **Admin UI**: scan, bulk compress, live progress bar, per-image results.
- **Settings page**: size limit, engine, TinyPNG key, backup toggle, max dimension.
- **WP-CLI** commands: `wp iub scan` and `wp iub compress [--limit=KB]`.