<?php
declare(strict_types=1);

const FAVICONS_DIR = DATA_PATH . '/favicons/';
const DEFAULT_FAVICON = PUBLIC_PATH . '/themes/icons/default_favicon.ico';
/** Number of bytes read at the beginning of a Web page to search for its favicon */
const FAVICON_PAGE_READ_LIMIT = 524288;	// 512 KiB
/** Maximum number of `<link rel="icon">` of a Web page tried when searching its favicon */
const FAVICON_MAX_LINKS = 10;
/** Duration in seconds after which a favicon search starts no new request */
const FAVICON_SEARCH_DURATION = 30;

function isImgMime(string $content): bool {
	//Based on https://github.com/ArthurHoaro/favicon/blob/3a4f93da9bb24915b21771eb7873a21bde26f5d1/src/Favicon/Favicon.php#L311-L319
	if ($content == '') {
		return false;
	}
	if (!extension_loaded('fileinfo')) {
		return true;
	}
	$fInfo = finfo_open(FILEINFO_MIME_TYPE);
	if ($fInfo === false) {
		return true;
	}
	$content = finfo_buffer($fInfo, $content);
	$isImage = str_contains($content ?: '', 'image');
	return $isImage;
}

function faviconCachePath(string $url): string {
	return CACHE_PATH . '/' . sha1($url) . '.ico';
}

/**
 * The Referer header a browser would send with its default referrer policy (`strict-origin-when-cross-origin`):
 * the address without credentials nor fragment for the same origin, only the origin for another origin,
 * and none from HTTPS to HTTP.
 * @return array<int,string> cURL options
 */
function faviconRefererOptions(string $from, string $to): array {
	$from = \SimplePie\Misc::url_remove_credentials($from);
	$fromParts = parse_url($from);
	$fromScheme = strtolower($fromParts['scheme'] ?? '');
	if (!is_array($fromParts) || empty($fromParts['host']) || !in_array($fromScheme, ['http', 'https'], true)) {
		return [];
	}
	if (FreshRSS_http_Util::compareURLOrigins($from, $to)) {
		return [CURLOPT_REFERER => explode('#', $from, 2)[0]];
	}
	// None from HTTPS to HTTP
	$toScheme = strtolower(parse_url($to)['scheme'] ?? '');
	if ($fromScheme === 'https' && $toScheme !== 'https') {
		return [];
	}
	// Another origin: send only the origin
	return [CURLOPT_REFERER => $fromScheme . '://' . strtolower($fromParts['host']) .
		(isset($fromParts['port']) ? ':' . $fromParts['port'] : '') . '/'];
}

/**
 * Time after which a favicon search started now must not start new requests.
 */
function faviconSearchDeadline(): int {
	return time() + FAVICON_SEARCH_DURATION;
}

/**
 * cURL options for a request of a favicon search: its timeout ends at the deadline of the search, if earlier than the default timeout.
 * @return array<int,int>|null null if the deadline has passed
 */
function faviconCurlOptions(int $deadline): ?array {
	$timeout = min(FreshRSS_Context::systemConf()->limits['timeout'], $deadline - time());
	return $timeout > 0 ? [CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_TIMEOUT => $timeout] : null;
}

/**
 * Lock the search of the favicon stored in `$dest`, so that only one search runs at a time for it.
 * @param-out resource|null $lock Set to the lock, released when this file handle is closed, e.g. at the end of the request
 * @return bool false if the favicon is already being searched
 * @phpstan-impure
 */
function faviconLock(string $dest, mixed &$lock = null): bool {
	$lock = null;
	$file = @fopen(CACHE_PATH . '/favicon-' . sha1($dest) . '.lock', 'c');
	if ($file === false) {
		return true;	// Search without lock, e.g. if the cache is not writable
	}
	if (!flock($file, LOCK_EX | LOCK_NB)) {
		fclose($file);
		return false;
	}
	$lock = $file;
	return true;
}

function searchFavicon(string $url, ?int $deadline = null): string {
	$url = trim($url);
	$deadline ??= faviconSearchDeadline();
	$curl_options = faviconCurlOptions($deadline);
	if ($url === '' || $curl_options === null) {
		return '';
	}
	['body' => $html, 'effective_url' => $effective_url, 'fail' => $fail] =
		FreshRSS_http_Util::httpGet($url, cachePath: CACHE_PATH . '/' . sha1($url) . '.html', type: 'html', curl_options: $curl_options,
			readLimit: FAVICON_PAGE_READ_LIMIT);
	if ($fail || $html === '') {
		return '';
	}
	$dom = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
	$links = $dom->querySelectorAll('link[href][rel~="icon" i]');

	// Use the base element for relative paths, if there is one
	$baseElement = $dom->querySelector('base[href]');
	$baseUrl = ($baseElement !== null) ? ($baseElement->getAttribute('href') ?? '') : $effective_url;

	$tried = [];
	$count = 0;
	foreach ($links as $link) {
		if (++$count > FAVICON_MAX_LINKS) {
			break;
		}
		if (!$link instanceof Dom\Element) {
			continue;
		}
		$href = trim($link->getAttribute('href') ?? '');
		$urlParts = parse_url($effective_url);

		// Handle protocol-relative URLs by adding the current URL's scheme
		if (substr($href, 0, 2) === '//') {
			$href = ($urlParts['scheme'] ?? 'https') . ':' . $href;
		}

		$href = \SimplePie\IRI::absolutize($baseUrl, $href);
		if ($href == false) {
			return '';
		}

		$iri = $href->get_iri();
		if ($iri == false) {
			continue;
		}
		$iri = FreshRSS_http_Util::checkUrl($iri, fixScheme: false);
		if (!is_string($iri) || $iri === '' || isset($tried[$iri])) {
			continue;
		}
		$tried[$iri] = true;
		if (($curl_options = faviconCurlOptions($deadline)) === null) {
			break;
		}
		$favicon = FreshRSS_http_Util::httpGet($iri, faviconCachePath($iri), 'ico',
			curl_options: faviconRefererOptions($effective_url, $iri) + $curl_options)['body'];
		if (isImgMime($favicon)) {
			return $favicon;
		}
	}
	return '';
}

/**
 * Downloads a favicon directly from a known image URL (e.g. from a feed's <image><url> or icon field).
 * Returns false without any fallback if the URL does not point to a valid image.
 */
function download_favicon_from_image_url(string $imageUrl, string $dest, ?int $deadline = null): bool {
	$imageUrl = FreshRSS_http_Util::checkUrl($imageUrl);
	$curl_options = faviconCurlOptions($deadline ?? faviconSearchDeadline());
	if (!is_string($imageUrl) || $imageUrl === '' || $curl_options === null) {
		return false;
	}
	$favicon = FreshRSS_http_Util::httpGet($imageUrl, faviconCachePath($imageUrl), 'ico', curl_options: $curl_options)['body'];
	if (!isImgMime($favicon)) {
		return false;
	}
	return file_put_contents($dest, $favicon) > 0;
}

function download_favicon(string $url, string $dest, ?int $deadline = null): bool {
	$url = FreshRSS_http_Util::checkUrl($url);
	if (!is_string($url) || $url === '') {
		return @copy(DEFAULT_FAVICON, $dest);
	}
	$deadline ??= faviconSearchDeadline();
	$favicon = searchFavicon($url, $deadline);
	if ($favicon == '') {
		$rootUrl = preg_replace('%^(https?://[^/]+).*$%i', '$1/', $url) ?? $url;
		if ($rootUrl != $url) {
			$url = $rootUrl;
			$favicon = searchFavicon($url, $deadline);
		}
		if ($favicon == '') {
			$link = FreshRSS_http_Util::checkUrl($rootUrl . 'favicon.ico', fixScheme: false) ?: '';
			$curl_options = faviconCurlOptions($deadline);
			$favicon = $link === '' || $curl_options === null ? '' : FreshRSS_http_Util::httpGet($link, faviconCachePath($link), 'ico',
				curl_options: faviconRefererOptions($url, $link) + $curl_options)['body'];
			if (!isImgMime($favicon)) {
				$favicon = '';
			}
		}
	}
	return ($favicon != '' && file_put_contents($dest, $favicon) > 0) ||
		@copy(DEFAULT_FAVICON, $dest);
}

function contentType(string $ico): string {
	$ico_content_type = 'image/x-icon';
	if (function_exists('mime_content_type')) {
		$ico_content_type = mime_content_type($ico) ?: $ico_content_type;
	}
	switch ($ico_content_type) {
		case 'image/svg':
			$ico_content_type = 'image/svg+xml';
			break;
	}
	return $ico_content_type;
}
