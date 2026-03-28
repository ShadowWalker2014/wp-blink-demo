# Blink × WordPress Demo

AI-powered WordPress site built with [Blink](https://blink.new) on WP Engine.

**Live site:** [blinkdemo.wpenginepowered.com](https://blinkdemo.wpenginepowered.com)

## What's Inside

### Custom Theme (`wp-content/themes/blink-starter/`)
Block theme with dark design system, custom typography, and full-site editing support.

### Blink Connect Plugin (`wp-content/plugins/blink-connect/`)
WordPress plugin that integrates Blink SDK features into any WP site:
- **AI Chat** — conversational AI widget (shortcode + Gutenberg block)
- **AI Image Generation** — text-to-image with editing capabilities
- **Smart Forms** — database-powered forms that write directly to Blink tables
- **Auth Button** — OAuth sign-in for gated AI features

Includes both classic shortcodes and native Gutenberg blocks.

### Page Content (`site-content/`)
Gutenberg block markup for all site pages (home, about, contact, demos).

## Local Development

```bash
docker compose up -d
```

WordPress at [http://localhost:8080](http://localhost:8080) — admin: `admin` / `admin`

Theme and plugins are volume-mounted, so changes reflect on refresh.

### Building Gutenberg Blocks

```bash
cd wp-content/plugins/blink-connect
npm install
npm run build
```

## Deployment

Files are deployed to WP Engine via rsync. Page content is pushed via the WP REST API.

## Architecture

```
wp-content/
  themes/blink-starter/     ← Block theme (design system, templates, patterns)
  plugins/blink-connect/    ← Blink SDK integration (shortcodes + blocks)

site-content/
  pages/                    ← Gutenberg block markup for each page
```
