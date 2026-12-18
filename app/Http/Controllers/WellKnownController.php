<?php

namespace App\Http\Controllers;

use App\Core\Seo\LlmsMap;
use App\Core\Seo\Robots;
use App\Core\Seo\TextPage;
use Illuminate\Http\Response;

/**
 * The two files at the root that are addressed to programs: robots.txt (the
 * rules) and llms.txt (the map). Both are composed per storefront, which is
 * why neither can be a file in public/ any more.
 */
class WellKnownController extends Controller
{
    public function robots(): Response
    {
        return response(Robots::render(), 200)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    public function llms(): Response
    {
        // Nobody is invited: there is no map. The alternative — publishing a
        // guide to the shop for readers robots.txt has just turned away —
        // is the shop saying two different things at the same address.
        abort_unless(Robots::invitesAgents(), 404);

        return TextPage::respond(LlmsMap::render());
    }
}
