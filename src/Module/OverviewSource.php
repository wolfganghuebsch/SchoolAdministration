<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module that tells the tab "Übersicht" what is coming up in an entry
 * (user decision 2026-12-26). Only asked for entries the person sees in
 * the tab "Inhalt". Only counts and dates, never a student's name.
 */
interface OverviewSource
{
    /**
     * What this person still has to do in the entry ("Jetzt zu tun").
     *
     * @return list<array{date: string, text: string, until?: bool}> date "Y-m-d" shown on the right or '' (until: "bis …"), plain text without that date
     */
    public function openSteps(Entry $entry, int $userId): array;

    /**
     * Dates of the entry ("Nächste Termine"); past ones are left out by the page.
     *
     * @return list<array{date: string, time: string, title: string}> date "Y-m-d", plain text; the page adds the name of the module
     */
    public function overviewDates(Entry $entry): array;
}
