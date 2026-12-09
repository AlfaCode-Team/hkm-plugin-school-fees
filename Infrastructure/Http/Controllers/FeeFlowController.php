<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Pageflow\Http\PageflowResponder;
use Plugins\SchoolFees\API\Contracts\SchoolFeesContract;
use Plugins\SchoolFees\Infrastructure\Http\LedgerQuery;

/**
 * Pageflow (SPA) controller — the server half of `ui/admin/Pages/Fees/*`.
 *
 * Renders the FIRST PAINT only. Filtering, paging and everything after the
 * first load go to the JSON API under `/api/fees`, which carries the same
 * `auth` filter. The ledger and the schedule read through the SAME published
 * contract the JSON API does, so the page and the API cannot drift.
 *
 * Nothing about what a pupil owes is computed here or in the page. The price
 * check on the schedule page calls `/api/fees/amount`, which is the resolver.
 */
final class FeeFlowController
{
    public function __construct(
        private readonly PageflowResponder $pageflow,
        private readonly SchoolFeesContract $fees,
    ) {}

    /** GET /fees/payments — component "Fees/Payments" on the admin surface. */
    public function payments(Request $request): Response
    {
        $filters = LedgerQuery::fromRequest($request);

        return $this->pageflow->render($request, 'Fees/Payments', 'admin', [
            'page'    => $this->fees->ledger(
                $filters,
                $request->integer('page') ?: 1,
                LedgerQuery::PER_PAGE,
            )->toArray(),
            // Echoed so the toolbar opens as the URL asked. A filtered link
            // that renders an unfiltered toolbar says the filter did not apply.
            'filters' => $filters,
        ]);
    }

    /** GET /fees/schedule — component "Fees/Schedule" on the admin surface. */
    public function schedule(Request $request): Response
    {
        return $this->pageflow->render($request, 'Fees/Schedule', 'admin', [
            'schedule' => $this->fees->schedule()->toArray(),
        ]);
    }
}
