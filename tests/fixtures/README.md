# Test fixtures

Local copies of feeds, OPML files, and Web pages, for tests that need some content over HTTP without depending on the Internet.

## Serving the fixtures over HTTP

[`router.php`](router.php) is a router for PHP’s built-in Web server:

```sh
php -S 127.0.0.1:8000 tests/fixtures/router.php
curl 'http://127.0.0.1:8000/feeds/rss.xml'
```

* `http://fixtures.invalid` in the served files is replaced by the address of the server as requested (`http://` + `Host` header),
	so that the links of the fixtures point back to the server, whatever its address (e.g. `127.0.0.1:8000`, or the name of a Docker container).
* Every response has an `ETag` and a `Last-Modified` header, and a conditional request (`If-None-Match`, `If-Modified-Since`) gets a `304 Not Modified`.
* Query parameters to change the response of any path (they can be combined):
	* `status=503`: HTTP status code (the body is still the file, if it exists)
	* `delay=1.5`: wait before answering, in seconds (maximum 30)
	* `redirect=/feeds/atom.xml`: redirect there, with the status `301`, or the one of `status=3xx`
	* `type=text/html`: `Content-Type` of the response, instead of the one guessed from the extension of the file
	* `header=Retry-After: 60`: additional response header (repeat with `header[]=…`)
	* `auth=user:password`: require HTTP Basic authentication (`401` otherwise)
	* `validators=0`: no `ETag` nor `Last-Modified`, like some servers
* `/generated/rss.xml?items=50&size=100000`: an RSS feed of `items` items (default 10, maximum 10000) having `size` bytes of content each (default 100, maximum 16 MiB), always the same for the same parameters.
* Environment variables:
	* `FRESHRSS_FIXTURES_ROOT`: directory to serve instead of `tests/fixtures/`, e.g. a copy, to change a feed between two refreshes (e.g. replacing `feeds/rss.xml` by `feeds/rss-v2.xml`)
	* `FRESHRSS_FIXTURES_LOG`: file to which one JSON line is appended for each request (method, URI, status, user agent)
* FreshRSS refuses to fetch from internal addresses such as `127.0.0.1` by default:
	add the address of the server to `internal_host_allowlist` in `data/config.php` (e.g. `'internal_host_allowlist' => ['127.0.0.1:8000'],`).
* Only files with a known extension are served (`.atom`, `.html`, `.json`, `.opml`, `.png`, `.rss`, `.txt`, `.xml`), and nothing outside of the served directory.

## Content

### `feeds/`

All the items have a fixed date (in January 2024), unless stated otherwise.

| File | Content |
| --- | --- |
| `rss.xml` | RSS 2.0, 3 items: GUIDs `rss-1`, `rss-2` and a permalink; HTML entities in a title; `content:encoded`; `dc:creator` and `author`; a category with comma-separated tags |
| `rss-v2.xml` | Next version of `rss.xml` (same URL once copied over it): `rss-1` modified, `rss-2` gone, the permalink item unchanged, `rss-4` new |
| `atom.xml` | Atom 1.0, 3 entries: relative URLs resolved with `xml:base` (also per entry), HTML and XHTML content, a summary without content nor `published` date, two authors |
| `jsonfeed.json` | [JSON Feed](https://www.jsonfeed.org/) 1.1, 2 items: `content_html`, `content_text`, tags, an attachment |
| `dotnotation.json` | Custom JSON for the `JSON+DotNotation` type, 2 items (see `opml/freshrss.opml` for the paths) |
| `xpath.html` | HTML page for the `HTML+XPath` type: 2 articles (one with a relative link, one with an image), and an aside with the same class that is not an article |
| `xpath.xml` | XML document for the `XML+XPath` type: 2 books |
| `html-json.html` | HTML page embedding JSON in a `<script>`, for the `HTML+XPath+JSON+DotNotation` type |
| `latin1.xml` | RSS encoded in ISO-8859-1 (declared in the XML declaration) |
| `bad-encoding.xml` | RSS declared as UTF-8, with ISO-8859-1 bytes in a title (invalid UTF-8) |
| `bom.xml` | RSS starting with a UTF-8 byte order mark |
| `duplicate-guids.xml` | RSS, 4 items, of which 2 share the same GUID |
| `no-guid-no-date.xml` | RSS, 3 items without GUID nor date: with only a title, with a link, and with neither title nor link |
| `dates.xml` | RSS, 5 items: RFC 822 dates with a named and a numeric time zone, ISO 8601 in `dc:date`, an invalid date, a date in 2100 |
| `relative-urls.xml` | RSS with root-relative and `xml:base`-relative links and images |
| `enclosures.xml` | RSS with an `<enclosure>` (URL with a query string), a `media:group` of two videos with a `media:thumbnail`, a `media:content` image with a description and credit |
| `rtl.xml` | Atom in Arabic and Hebrew (`xml:lang`), mixed with left-to-right words |
| `empty.xml` | Valid RSS without any item |
| `invalid.xml` | Truncated XML |
| `not-a-feed.html` | HTML page that is not a feed, but links to `rss.xml` (feed autodiscovery) |

### `opml/`

| File | Content |
| --- | --- |
| `basic.opml` | RSS and Atom in a category, and a JSON Feed without category |
| `nested.opml` | Categories nested on 3 levels, the `category` attribute, an empty category |
| `freshrss.opml` | The FreshRSS extensions of OPML: `HTML+XPath`, `XML+XPath`, `JSON+DotNotation`, `HTML+XPath+JSON+DotNotation`, `JSONFeed`, full content with CSS selectors, priority, unicity criteria, filter actions, TTL (incl. muted), cURL options |
| `edge-cases.opml` | All the edge-case feeds, a large generated feed, and feeds in error (invalid XML, 404, 500, redirect) |
| `invalid.opml` | Malformed OPML |

### `pages/`

`article-1.html` … `article-4.html`, the Web pages the items link to, with the article in `div.main` (for the full content with `frss:cssFullContent`), and an element `.ad` to remove (`frss:cssContentFilter`).
`index.html` is the website of the feeds (with feed autodiscovery), and `img/pixel.png` a 1×1 image.

### `import/`

| File | Content |
| --- | --- |
| `starred.json` | Favourite and labelled articles, in the JSON format exported by FreshRSS (Google Reader-like), from a feed that is not subscribed |
| `subscriptions.txt` | A plain list of feed URLs |

### `migrations/`, `migrations_with_failing/`

Used by the unit tests of `Minz_Migrator`.
