<?php

namespace App\Core\Http;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * Laravel's session start, except that "the previous address" is a PAGE.
 *
 * Laravel leaves out what its own `ajax()` recognises, and HTMX does not send
 * that header: the bell asking for its list every minute became the address a
 * `back()` without a Referer led to, and a person was shown a piece of the top
 * bar as a page. A boosted link and a history restore do ask for whole pages.
 */
class RememberPages extends StartSession
{
    protected function storeCurrentUrl(Request $request, $session)
    {
        if (self::isFragment($request)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }

    public static function isFragment(Request $request): bool
    {
        return $request->hasHeader('HX-Request')
            && ! $request->hasHeader('HX-Boosted')
            && ! $request->hasHeader('HX-History-Restore-Request');
    }
}
