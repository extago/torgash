<?php

namespace App\Core\Seo;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * One page, one address — enforced with a 301 rather than hoped for.
 *
 * `/catalog/`, `//catalog` and `/Catalog` are the same page to a shop and three
 * pages to a crawler, and every one of them is reachable today: Laravel's
 * router trims the trailing slash itself and matches the rest, so the duplicate
 * answers 200 and nobody notices. A canonical tag would cover it, but a 301 is
 * the stronger statement and it also fixes the link that was pasted wrong.
 *
 * NOT stored rows in the redirect table: those record a rename, which is a fact
 * about the past that has to survive. This is a rule about shape, computed the
 * same way for every address, and a table of it would be infinite.
 *
 * Off by default, and each part switchable on its own; the redirect only ever
 * fires when the result differs. Except the front controller
 * ({@see withoutFrontController()}): `/index.php/catalog` is nobody's taste.
 *
 * **Lower-casing waits for a 404** ({@see lowercase()}, asked by the renderer
 * in bootstrap/app.php after the redirect table). Done up front it rewrote
 * addresses where a capital MEANS something — the key of a shared wishlist, of
 * a gift card, of "stop these letters", a slug imported with capitals — and
 * sent working links to a 404 (a live shop, 2026-12-18). An address that
 * answers as typed is never touched.
 *
 * These 301s are not for the browser to keep: one without Cache-Control is
 * remembered for good, so a switch turned off went on redirecting.
 *
 * GET and HEAD only, and never under /admin or /api: a 301 on a POST loses the
 * body, and a machine's address is not the shop's to tidy.
 *
 * A GLOBAL middleware rather than one in the `web` group, because the group
 * runs only once a route has matched, and `//catalog` or `/Catalog` matches
 * nothing at all — precisely the address that needs the redirect. The price is
 * that the storefront is not resolved yet, so these three switches are read
 * shop-wide rather than per storefront, which is right: the shape of an address
 * is the engine's rule, not a shopfront's decoration.
 */
class NormaliseUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($target = $this->legacyAddress($request)) {
            return redirect($target, 301);
        }

        if (($clean = $this->withoutFrontController($request)) !== null) {
            if ($this->mayRedirect($request)) {
                return self::to($request->getSchemeAndHttpHost().$clean);
            }

            $this->readAs($request, $clean);
        }

        if ($target = $this->target($request)) {
            return self::to($target);
        }

        return $next($request);
    }

    /**
     * The one redirect that cannot wait for a 404: the old shop's front
     * controller.
     *
     * `/index.php?dispatch=products.view&product_id=12` arrives with its front
     * controller already stripped, so PHP sees the path `/` — which the home
     * page answers with a cheerful 200, and nothing ever 404s for the exception
     * handler to catch. A shop moving from another engine has thousands of such
     * addresses in its file, and they are the ones with links pointing at them.
     *
     * Asked only when the address has a query string AND no path of its own, so
     * an ordinary page costs no query at all, and the homepage costs one only
     * when somebody arrives with `?utm_source=…` on it.
     */
    protected function legacyAddress(Request $request): ?string
    {
        if (! $request->isMethodSafe() || $request->getQueryString() === null) {
            return null;
        }

        if (trim($request->getPathInfo(), '/') !== '') {
            return null;
        }

        return app(RedirectManager::class)->redirectFor($request);
    }

    /**
     * The same address without the engine's own file in front, or null when it
     * is not there: `/index.php/catalog` is `/catalog`.
     *
     * The framework answers it like any other and writes every link of the
     * page with the file in it, canonical included — and the page cache files
     * a copy by the path, the same for both. One such visit gave every guest
     * of a live shop a page of `/index.php/…` links (2026-12-20).
     */
    protected function withoutFrontController(Request $request): ?string
    {
        $request->getBaseUrl(); // worked out on first asking
        // The base of the address itself, without a prefix a proxy names.
        $base = (string) (fn () => $this->baseUrl)->call($request);

        if (! str_ends_with($base, '/index.php')) {
            return null;
        }

        $rest = substr($request->getRequestUri(), strlen($base));

        return substr($base, 0, -strlen('/index.php')).(str_starts_with($rest, '/') ? '' : '/').$rest;
    }

    /**
     * The request goes on as if it had been asked for at the clean address, so
     * what it writes is clean too. For what a 301 would spoil: a POST, the
     * admin, a machine.
     */
    protected function readAs(Request $request, string $uri): void
    {
        $request->server->set('REQUEST_URI', $uri);

        // The framework keeps what it worked out from the address; not
        // initialize(), which would rebuild the body and the headers as well.
        (function () use ($uri) {
            $this->baseUrl = substr($this->baseUrl, 0, -strlen('/index.php'));
            $this->requestUri = $uri;
            $this->pathInfo = null;
        })->call($request);

        // The generator keeps the root of the request it has seen.
        URL::setRequest($request);
    }

    protected function mayRedirect(Request $request): bool
    {
        return $request->isMethodSafe() && ! $request->is('admin', 'admin/*', 'api/*');
    }

    /** The address this request should have used, or null when it is already right. */
    protected function target(Request $request): ?string
    {
        if (! $this->mayRedirect($request)) {
            return null;
        }

        [$path, $query] = self::parts($request);
        $normalised = $path;

        if (setting('core', 'url_collapse_slashes', false)) {
            $normalised = (string) preg_replace('#/{2,}#', '/', $normalised);
        }

        if (setting('core', 'url_strip_trailing_slash', false) && $normalised !== '/') {
            $normalised = rtrim($normalised, '/');
            $normalised = $normalised === '' ? '/' : $normalised;
        }

        if ($normalised === $path) {
            return null;
        }

        // Built from the request's own host, not from url(): this runs before
        // the storefront is resolved, and a shop with several domains would
        // otherwise send every visitor to whichever one APP_URL names.
        return $request->getSchemeAndHttpHost().$normalised.($query === '' ? '' : '?'.$query);
    }

    /** Where an address that was NOT FOUND goes when it has capitals in it, or null. */
    public static function lowercase(Request $request): ?Response
    {
        if (! $request->isMethodSafe() || $request->is('admin', 'admin/*', 'api/*') || ! setting('core', 'url_lowercase', false)) {
            return null;
        }

        [$path, $query] = self::parts($request);
        // Only the letters as typed: what is percent-encoded stays as it is.
        $lower = (string) preg_replace_callback('/%[0-9a-f]{2}|[A-Z]+/i', fn (array $m) => $m[0][0] === '%' ? $m[0] : strtolower($m[0]), $path);

        return $lower === $path ? null
            : self::to($request->getSchemeAndHttpHost().$lower.($query === '' ? '' : '?'.$query));
    }

    protected static function to(string $target): Response
    {
        return redirect($target, 301, ['Cache-Control' => 'no-cache, private']);
    }

    /**
     * Path and query cut by hand: parse_url() reads `//catalog` as a HOST and
     * finds no path at all, which sent it to the home page.
     *
     * @return array{0: string, 1: string}
     */
    protected static function parts(Request $request): array
    {
        return array_pad(explode('?', $request->getRequestUri(), 2), 2, '');
    }
}
