<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

/** One plausibility rule. Rules only read the data and never change it. */
interface Rule
{
    /** Short id, stored with the finding and used for the language variables chk_sent_<id>. */
    public function id(): string;

    /** @return iterable<Finding> */
    public function check(CheckContext $context): iterable;
}
