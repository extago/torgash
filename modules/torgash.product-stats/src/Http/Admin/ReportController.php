<?php

namespace Torgash\ProductStats\Http\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Torgash\Catalog\Support\CategoryTree;
use Torgash\ProductStats\Stats;

/**
 * The four questions, one tab each: what is rising, what is falling, what is
 * looked at and not bought, what has stopped selling — a category's subtree
 * when one is picked. 50 a page.
 */
class ReportController extends Controller
{
    public function index(Request $request, Stats $stats)
    {
        $report = in_array($request->query('report'), Stats::REPORTS, true) ? $request->query('report') : 'rising';
        $choices = match ($report) {
            'rising', 'falling' => Stats::COMPARE_DAYS,
            'unbought' => Stats::LOOK_DAYS,
            'stopped' => Stats::QUIET_DAYS,
        };
        $days = in_array((int) $request->query('days'), $choices, true) ? (int) $request->query('days') : ($report === 'stopped' ? 60 : 30);
        $categoryId = $request->integer('category') ?: null;

        $extra = [];
        $query = match ($report) {
            'rising' => $stats->moving($days, false, $categoryId),
            'falling' => $stats->moving($days, true, $categoryId),
            'stopped' => $stats->stopped($days, $categoryId),
            'unbought' => (function () use ($stats, $days, $categoryId, &$extra) {
                $found = $stats->unbought($days, $categoryId);
                $extra = ['conversion' => $found['conversion'], 'minViews' => $found['views']];

                return $found['query'];
            })(),
        };

        $since = $stats->startedOn();
        // How far back the report reads; a history younger than that shows
        // only part of the picture, and the page says so.
        $reach = match ($report) {
            'rising', 'falling' => $days * 2,
            default => $days,
        };

        return view('torgash.product-stats::admin.report', [
            'report' => $report,
            'days' => $days,
            'choices' => $choices,
            'categoryId' => $categoryId,
            'categories' => app(CategoryTree::class)->options(),
            'rows' => $query->paginate(50)->withQueryString(),
            'since' => $since,
            'young' => $since !== null && $since->gt(now()->startOfDay()->subDays($reach - 1)),
        ] + $extra);
    }
}
