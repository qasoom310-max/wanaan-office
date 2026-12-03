<?php

namespace App\Office\Website;

use RuntimeException;

/** Something went wrong talking to the website; the message is safe to show an agent. */
class WebsiteProblem extends RuntimeException
{
    /** True when the website did not answer in time: a change may or may not have been made. */
    public bool $noAnswer = false;

    public static function noAnswer(): self
    {
        $problem = new self('the website did not answer in time');
        $problem->noAnswer = true;

        return $problem;
    }
}
