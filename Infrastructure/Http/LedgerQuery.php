<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Http;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;

/**
 * Reads the ledger's filters off a request, once, for both the JSON API and
 * the Pageflow page — so the page's first paint and the list it later fetches
 * cannot read the same URL two ways.
 *
 * Values that are not recognised are normalised here, not passed through: a
 * date that is not a real day is dropped, so the page echoes back what was
 * actually applied. The repository validates again; this is for the echo.
 */
final class LedgerQuery
{
    public const PER_PAGE = 25;

    /** @return array{state:string,status:string,from:?string,to:?string,school_year:string,q:string} */
    public static function fromRequest(Request $request): array
    {
        $state = $request->string('state', 'live');

        return [
            'state'       => $state === 'trashed' ? 'trashed' : 'live',
            'status'      => $request->string('status', 'all'),
            'from'        => PaymentRepository::isoDate($request->string('from', '')),
            'to'          => PaymentRepository::isoDate($request->string('to', '')),
            'school_year' => trim($request->string('school_year', '')),
            'q'           => trim($request->string('q', '')),
        ];
    }
}
