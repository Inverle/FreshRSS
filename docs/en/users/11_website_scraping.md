# Website scraping

FreshRSS has a built-in [Web scraping](https://en.wikipedia.org/wiki/Web_scraping) engine that generates a feed from websites that have no RSS/Atom feed published.

## How to add

Go to “Subscription Management” where a new feed can be added.
Change the “Type of feed source” to one of:
- “HTML + XPath (Web scraping)”
- “HTML + CSS selectors (Web scraping)”
- “XML + XPath”
- “JSON Feed” (see [`jsonfeed.org`](https://www.jsonfeed.org/))
- “JSON (dot notation)”
- “HTML + XPath + JSON dot notation (JSON in HTML)”
- “Plain text (show diff)”

An additional list of text boxes to configure the Web scraping will show.

For HTML + XPath, [XPath 1.0](https://www.w3.org/TR/xpath-10/) is used as traversing language.

For HTML + CSS selectors, [CSS selectors](https://developer.mozilla.org/docs/Web/CSS/Guides/Selectors) are used instead, which are often simpler to write.

### Get the CSS selector

Firefox and Chromium: in the built-in “inspect” tool, right click on the node in the HTML, and chose “Copy” and “CSS Selector” (“Copy selector” in Chromium).
Such a selector is often longer than needed: a class of the element (e.g. `div.news-item`) is usually enough.

One selector finds the news items in the page, and the other ones are relative to each item. Suppose the page looks like this:

```html
<ul class="news">
	<li data-id="123">
		<h2><a href="/news/123">Some news item</a></h2>
		<img src="/images/123.png" alt="" />
		<p>Content of the news</p>
		<time datetime="2026-12-01T10:00:00+01:00">1 December</time>
	</li>
</ul>
```

Then the items are found by `ul.news > li`, and within each item, the title is `h2` and the content is `p`.

A CSS selector finds elements, of which the text is used. To take the value of an attribute instead, append `::attr(name)` to the selector
(this is not standard CSS, but a convention used by other scraping tools):

- The date is `time::attr(datetime)`.
- The link is `h2 > a` and the thumbnail is `img`: for those two, the `href` and `src` attributes are taken by default.
	Another attribute can be chosen like `img::attr(data-src)`.
- The item itself is designated by `:scope` (e.g. to take the full item as content), which can be left out before an attribute:
	the unique ID is `::attr(data-id)`.

The selectors supported are those of PHP: the pseudo-classes of browsers (e.g. `:not()`, `:has()`, `:nth-child()`) work,
but a relative selector cannot start with a combinator or `:scope` (not `> a` nor `:scope > a`).
With PHP older than 8.4, only simpler selectors are supported.
Static strings and computations are not possible: use the XPath mode for those.

### Get the XPath path

Firefox: the built-in “inspect” tool may be used to help create a valid XPath expression.
Select the node in the HTML, right click with your mouse and chose “Copy” and “XPath”.
The XPath is stored in your clipboard now.

### Get the JSON dotted path

Suppose the JSON to which you are subscribing to (or scraping) looks like this:

```json
{
	"data": {
		"items": [
			{
				"meta": {"title": "Some news item"},
				"content": "Content of the news",
				"links": ["https://example.net/1", "https://example.org/1"]
			},
			{
				"meta": {"title": "Some other news item"},
				"content": "Yet more content",
				"links": ["https://example.net/2", "https://example.org/2"]
			}
		]
	}
}
```

The *dot notation* and *bracket notation* (only numeric) are supported.

Then the items are under `data.items`, and within each item, the title is `meta.title`,
and the link would be `links[1]`.

It is a similar syntax to the JavaScript way to access JSON: `object.object.array[2].property`.

Support string concatenation with a syntax like: `meta.title & " some text"` using single-quotes or double-quotes.

## Tips & tricks

- [Timezone of date](https://github.com/FreshRSS/FreshRSS/discussions/5483)

## Recommended external manuals

- [XPath Scraping with FreshRSS, by Dan Q](https://danq.me/2022/09/27/freshrss-xpath/) (September 2022)
- A [crowdsourced collection of XPath/scraping settings](https://codeberg.org/gedankenstuecke/freshrss-xpath-scraping-settings-examples) for various websites (incl. News pages). Also has OPML files to easily import settings. (August 2025)
