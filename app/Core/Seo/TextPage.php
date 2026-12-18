<?php

namespace App\Core\Seo;

use Illuminate\Http\Response;

/**
 * The answer every text rendition gives: `/product/x.md`, an information
 * page's, an article's, and llms.txt that lists them.
 *
 * `text/plain`, deliberately: the address already says `.md`, every agent
 * reads the bytes, and the honest label (`text/markdown`) makes a browser
 * DOWNLOAD the file instead of showing it.
 *
 * `noindex`, because it is a second copy of a page that has its own address.
 * Yandex indexed a live shop's copies and showed them in the results beside
 * the product pages, some above them: raw "# Name" for a snippet, and a visitor who clicks
 * lands on plain text with nothing to buy. The header and not robots.txt: a
 * crawler that may not fetch the address never reads the header, and the
 * assistants these pages are for must be able to fetch them. And not a
 * `rel="canonical"` header beside it: that is a hint where this is an order,
 * and the two together contradict each other.
 */
class TextPage
{
    public static function respond(string $body): Response
    {
        return response($body, 200)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('X-Robots-Tag', 'noindex');
    }
}
