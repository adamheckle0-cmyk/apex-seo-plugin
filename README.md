# Apex SEO — WordPress Plugin

Exposes Elementor page data via the WordPress REST API for external apps (e.g. Next.js). Includes a UK GDPR/PECR-compliant cookie consent module with blocking modal overlay and automatic updates via GitHub Releases.

## Installation

1. Download `apex-seo.zip` from the [latest release](https://github.com/adamheckle0-cmyk/apex-seo-plugin/releases/latest)
2. In WordPress admin: **Plugins → Add New → Upload Plugin**
3. Upload the zip and activate

Once installed, future updates will appear automatically in **WP Admin → Dashboard → Updates**.

## Requirements

- WordPress 5.8+
- PHP 7.4+
- Elementor (for page CRUD endpoints)

## Features

- **REST API** — CRUD for Elementor pages, media upload, cache flush, template listing
- **Cookie Consent** — UK GDPR/PECR-compliant blocking modal, consent logging, granular categories, `[eca_cookie_policy]` shortcode
- **Auto-updates** — Pulls directly from GitHub Releases, no manual re-upload needed

## Authentication

Generate API keys under **Settings → Apex SEO** in the WordPress admin, then pass:
```
X-ECA-API-Key: <your-key>
```

## Changelog

### 2.4.0
- Added GitHub-based auto-update (WordPress 5.8+ Update URI pattern)

### 2.3.0
- Cookie consent blocking modal overlay with Accept All / Reject All
- Google Fonts selector for banner typography

### 2.1.0
- Page hierarchy support (`parent` param)

### 2.0.0
- Media upload endpoint, post_meta support, post_content for Yoast

### 1.0.0
- Initial release
