# Markdown for AI Agents (fork)

This is a fork of [Markdown for AI Agents](https://wordpress.org/plugins/markdown-for-ai-agents/) 1.0.0 by
[Selvakumar Duraipandian](https://github.com/selvasudar). The original plugin is only published on wordpress.org; the first commit in this
repository is that version, unchanged, so `git diff upstream-1.0.0` shows exactly what I changed.

The plugin serves a Markdown version of posts, pages and the home page when a client sends
`Accept: text/markdown`. Browsers keep getting the normal HTML page.

## Changes in 1.0.2

- Markdown responses send `Cache-Control: private, no-store` and define `DONOTCACHEPAGE`, so page caches that
  ignore `Vary: Accept` do not store the Markdown version and serve it to browsers.

## Changes in 1.0.1

- Only the main content is converted (`<main>`, else `<article>`, else `<body>`), with the page title and URL on top.
- Header, navigation, breadcrumbs, sidebar, footer, forms, buttons, ads, table of contents and related posts are
  removed before conversion. Add your own selectors with the filter `markdown_for_ai_agents_remove_selectors`.
- Image and caption become separate paragraphs; `&amp;` and other entities become plain characters outside code
  blocks.
- Fixed the "Undefined variable $markdown" warning on every Markdown request, and removed the `X-Markdown-Tokens`
  header (it was always 1).
- `Vary: Accept` is added to the existing `Vary` header, also on the HTML version, instead of replacing it.
- `Update URI: false`, so an update of the original plugin cannot overwrite these changes.

## Cache Enabler

Cache Enabler loads before any plugin and serves its cached HTML to every request that accepts `text/html`, so an
agent that sends `Accept: text/markdown, text/html` gets the cached HTML. Add this to `wp-config.php`, above the
line that loads `wp-settings.php`:

```php
// Markdown for AI Agents + Cache Enabler: an agent that asks for text/markdown must not get the cached HTML.
// Cache Enabler (advanced-cache.php, loaded before any plugin) only serves and stores pages for requests that
// accept text/html, so markdown requests keep only text/markdown in their Accept header.
if (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'text/markdown') !== false) {
    $_SERVER['HTTP_ACCEPT'] = 'text/markdown';
}
```

Test it with:

```bash
curl -s -H 'Accept: text/markdown' https://www.example.com/some-post/ | head
```

## Server and CDN caches

A cache in front of WordPress (an nginx or Varnish page cache at your host, or a CDN such as Cloudflare) answers
before PHP runs, so this plugin cannot change what it serves. If such a cache ignores `Vary: Accept`, an agent gets
the cached HTML. Configure the cache to pass requests whose `Accept` header contains `text/markdown` to WordPress
(bypass), or add the `Accept` header to its cache key. Since 1.0.2 the Markdown response itself is sent with
`Cache-Control: private, no-store`, so such a cache does not store it.

## License

GPLv2 or later, like the original plugin. See [LICENSE](LICENSE).
