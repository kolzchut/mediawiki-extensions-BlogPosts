# Blog Posts

## Purpose
The purpose of this extension is to pull data from a remote WordPress RESTful API and display it in a dedicated block.

The block is the `<blogposts>` parser tag. It fetches the posts on the server
while the page is parsed, so the parser cache decides how often the blog is
asked. The extension has no API module: the `action=get-posts` module, which
fetched from the blog on every call, was removed in 0.2.0.

## Requirements
- MediaWiki 1.39+
- PHP 8.1+

## Configuration

The following options are present in `extension.json`, under `config.BlogPostsConfig.value` -

| Name           | Type    | Default | Description
|----------------|---------|---------|-------------
| blogURL        | String  | null    | URL of the REST API to query. Fetched server-side only; never sent to the browser
| requestHeaders | Array   | []      | Extra HTTP headers for that fetch, as `name => value`
| morePostsUrl   | String  | null    | URL for the "more posts" link, as readers see it
| postsPerPage   | Integer | 4       | Number of posts to display per page
| initialPage    | Integer | 1       | The initial page number to start from

### Fetching through an internal address

`blogURL` is only ever fetched by the server, so it does not have to be the
blog's public address. When the public hostname sits behind an edge that
challenges plain HTTP clients, point `blogURL` at the blog's web server
directly and use `requestHeaders` to tell it which site is being asked for:

```php
$wgBlogPostsConfig['blogURL']        = 'http://blog-web-server/?rest_route=/wp/v2/posts/';
$wgBlogPostsConfig['requestHeaders'] = [
	'Host' => 'blog.example.org',
	'X-Forwarded-Proto' => 'https',
];
$wgBlogPostsConfig['morePostsUrl']   = 'https://blog.example.org';
```

Post links and image URLs in the response are unaffected: WordPress builds
them from its own `home`/`siteurl` settings, not from the request.

### When the fetch fails

The widget's container carries `data-blogposts-state`: `ok`, `empty` (the
blog answered with no posts) or `error` (the fetch failed). The reason for an
`error` is logged to the `BlogPosts` log channel, with the HTTP status. A page
rendered with a failed fetch is parser-cached for five minutes only, so it
recovers on its own once the blog answers again.

The fetch runs during the parse, so the parse waits for it. It is limited to
3 seconds (2 of them for the connection) instead of `$wgHTTPTimeout`, 25
seconds by default; a blog slower than that counts as a failed fetch. A
successful parse is kept for the parser-cache lifetime, so the fetch happens
only when the page is re-parsed, and the limit can bite only if that re-parse
meets a slow (cold) WordPress; the resulting failure is cached for 300 seconds,
as above.

## Dependencies
This extension depends on the existence of FontAwesome for its icons.

## Changelog

### 0.2.2
- Load each post's image only when the reader gets near it
  (`loading="lazy"`), and print its width and height when WordPress gives them

### 0.2.1
- Limit the parse-time fetch to 3 seconds, so a slow blog no longer holds the
  parse of the page with the widget for up to `$wgHTTPTimeout` (25 s)

### 0.2.0
- Remove the `action=get-posts` API module. It made an uncached request to
  the blog for every anonymous call, and nothing has called it since the
  "load more posts" script was removed in 2023. The `<blogposts>` tag does
  not use it

### 0.1.1
- Print each post's title, link and image URL as escaped text. The title's
  HTML entities are still decoded first, so `&#8211;` shows as a dash
- Leave out a post's link or image when its URL is not an `http://` or
  `https://` URL

### 0.1.0
- Add `requestHeaders`, so `blogURL` can address the blog's web server directly
- A failed fetch is told apart from an empty blog (`data-blogposts-state`),
  is logged with its HTTP status, and is parser-cached for five minutes only
- Stop publishing `blogURL` to client-side `mw.config`; no client code used it

### 0.0.1
- Modernized to use service injection and instance-based hook handlers
- Replaced `AutoloadClasses` with `AutoloadNamespaces` (PSR-4)
- Added hook interfaces (`ParserFirstCallInitHook`, `ResourceLoaderGetConfigVarsHook`)
- Replaced `global $wgBlogPostsConfig` with `MainConfig` service injection
- Moved PHP classes to `includes/` with `MediaWiki\Extension\BlogPosts` namespace
- Renamed `modules/` to `resources/`
- Updated to `manifest_version` 2
