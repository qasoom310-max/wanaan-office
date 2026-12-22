<?php

namespace App\Http\Controllers;

use App\Office\Erp\FareSeo;
use Illuminate\Http\Response;

use function Illuminate\Support\defer;

/**
 * The ERP's Rent Car Fares page rings here the moment someone presses "Generate with
 * Marketing Manager", so the office looks at the ERP now and not at the next beat of
 * its timer (owner, 2026-12-22).
 *
 * The call comes from that person's browser, on another address: no session, no key,
 * and it carries nothing. Anyone can send it, so it is worth only what the timer
 * would do anyway, a few times a minute ({@see FareSeo::mayAnswerRing()}). The answer
 * is always the same and says nothing about what was found.
 */
class FareSeoRingController extends Controller
{
    public function __invoke(FareSeo $fareSeo): Response
    {
        if ($fareSeo->mayAnswerRing()) {
            // The browser has gone by then, and his turn may take minutes.
            ignore_user_abort(true);
            defer(fn () => $fareSeo->answerRing());
        }

        return response()->noContent();
    }
}
