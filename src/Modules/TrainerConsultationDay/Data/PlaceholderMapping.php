<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\ColumnMatcher;
use SchoolAdministration\Import\FieldMapping;
use SchoolAdministration\Import\StandardField;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Letters\XmlTemplate;

/**
 * Field mapping of an entry: placeholder of the letter template => column
 * of the imported data, plus the column that decides who gets one letter
 * ("one letter per"). Only these two sources exist.
 *
 * A placeholder is filled from
 * - the column the user saved for it (status "saved"),
 * - entry values for the automatic fields (Placeholders::FIELDS; a column
 *   only if saved explicitly),
 * - else a column with the same name (status "exact", "recognised"),
 * - for the contact person of the company the column of the trainer: it is
 *   the same person (user decision 2026-12-27, "ansprechpartner ist der
 *   ausbilder"), so [Ansprechpartner] needs no choice (status "exact"),
 * - nothing ("missing"). Similar column names are only suggested.
 *
 * Fixed technical field (not in the letter): "E-Mail (Versand)" (EMAIL),
 * the address for mails and for the pre-created accounts. Saved like the
 * placeholders under its own key; an e-mail field of the letter may use
 * the same column (shareEmail()).
 *
 * Internally the plugin still needs to know some columns (e.g. class,
 * company, trainer e-mail) for class groups, recipients and bookings.
 * roles() guesses them from the mapped placeholders and the column names;
 * the user never sees these roles.
 */
final class PlaceholderMapping
{
    /** Key of the grouping column in saved maps and patterns. */
    public const GROUP = '@group';
    /** Key of the fixed field "E-Mail (Versand)" in saved maps and patterns. */
    public const EMAIL = '@email';

    public const SAVED = 'saved';
    public const EXACT = 'exact';
    public const SUGGESTED = 'suggested';
    public const AUTO = 'auto';
    public const MISSING = 'missing';

    /** Always filled from the entry. */
    public const AUTOMATIC = Placeholders::AUTOMATIC;
    /** Filled automatically unless a column is chosen for them explicitly. */
    public const OPTIONAL_AUTOMATIC = Placeholders::OPTIONAL_AUTOMATIC;

    /** Names of the trainer = contact person of the company (ColumnMatcher::normalize). */
    private const CONTACT_NAMES = [
        'ausbilder', 'ausbilderin', 'ausbildende', 'ausbildender', 'ausbildername', 'nameausbilder', 'namedesausbilders',
        'ansprechpartner', 'ansprechpartnerin', 'ansprechperson', 'ansprechpartnername', 'nameansprechpartner',
        'ansprechpartnerbetrieb', 'ansprechpartnerimbetrieb', 'ansprechpersonbetrieb', 'ansprechpersonimbetrieb',
        'kontaktperson',
    ];

    /**
     * @param list<string>          $header column names of the data
     * @param array<string, string> $saved  placeholder key (XmlTemplate::key) => column name, '' = explicitly none
     */
    public function __construct(
        private readonly array $header,
        private readonly array $saved,
        private readonly ?string $group = null
    ) {
    }

    /** A field of the letter that holds an e-mail address, e.g. [E-Mail], [Ausbilder-Mail]. */
    public static function isEmailField(string $placeholder): bool
    {
        return $placeholder !== self::EMAIL && (new ColumnMatcher())->match($placeholder) === StandardField::TRAINER_EMAIL;
    }

    /**
     * Column of "E-Mail (Versand)":
     * - saved: the saved column (SAVED) or explicitly none (MISSING),
     * - not saved yet: the column of an e-mail field of the letter (EXACT),
     *   else a column named like an e-mail (SUGGESTED), else MISSING.
     * Unsaved guesses are used too, so older entries keep working.
     *
     * @return array{column: ?string, status: string}
     */
    public function resolveEmail(): array
    {
        if (array_key_exists(self::EMAIL, $this->saved)) {
            $column = $this->column($this->saved[self::EMAIL]);
            if ($column !== null) {
                return ['column' => $column, 'status' => self::SAVED];
            }
            if ($this->saved[self::EMAIL] === '') {
                return ['column' => null, 'status' => self::MISSING];
            }
        }
        foreach ($this->saved as $key => $name) {
            if (str_starts_with((string) $key, '@') || !self::isEmailField((string) $key)) {
                continue;
            }
            $column = $this->column($name);
            if ($column !== null) {
                return ['column' => $column, 'status' => self::EXACT];
            }
        }
        $roles = (new ColumnMatcher())->suggest($this->header);
        $index = array_search(StandardField::TRAINER_EMAIL, $roles, true);
        return $index !== false
            ? ['column' => $this->header[$index], 'status' => self::SUGGESTED]
            : ['column' => null, 'status' => self::MISSING];
    }

    public function emailColumn(): ?string
    {
        return $this->resolveEmail()['column'];
    }

    /**
     * One column may fill both "E-Mail (Versand)" and the e-mail fields of
     * the letter: an empty e-mail field gets the column of "E-Mail
     * (Versand)"; without it, "E-Mail (Versand)" gets the column of the
     * first e-mail field.
     *
     * @param array<string, string> $map field key => column ('' = none)
     * @param list<string> $emailKeys keys of the e-mail fields that may be filled
     * @return array<string, string>
     */
    public static function shareEmail(array $map, array $emailKeys): array
    {
        $email = $map[self::EMAIL] ?? '';
        if ($email !== '') {
            foreach ($emailKeys as $key) {
                if (($map[$key] ?? '') === '') {
                    $map[$key] = $email;
                }
            }
            return $map;
        }
        foreach ($emailKeys as $key) {
            if (($map[$key] ?? '') !== '') {
                $map[self::EMAIL] = $map[$key];
                break;
            }
        }
        return $map;
    }

    /** True if the user has saved a choice for this field (a column or "none"). */
    public function isSaved(string $placeholder): bool
    {
        return array_key_exists(XmlTemplate::key($placeholder), $this->saved);
    }

    /** Always automatic (also under its English alias or an older name). */
    public static function isAutomatic(string $placeholder): bool
    {
        return in_array(Placeholders::canonical($placeholder), self::AUTOMATIC, true);
    }

    /** Automatic unless a column is saved for it. */
    public static function hasAutomatic(string $placeholder): bool
    {
        return in_array(Placeholders::canonical($placeholder), self::OPTIONAL_AUTOMATIC, true);
    }

    /** A field or column that names the trainer, e.g. [Ansprechpartner/in] or "Ausbilder". */
    public static function isContact(string $name): bool
    {
        return in_array(ColumnMatcher::normalize($name), self::CONTACT_NAMES, true);
    }

    /**
     * Column of the trainer: the one saved for another name of the same
     * person, else (only if nothing is saved for this field) the only
     * column with such a name. None on a day for parents.
     */
    private function contactColumn(bool $saved): ?string
    {
        foreach ($this->saved as $key => $name) {
            if (self::isContact((string) $key) && ($column = $this->column($name)) !== null) {
                return $column;
            }
        }
        $columns = array_values(array_filter($this->header, self::isContact(...)));
        return !$saved && count($columns) === 1 ? $columns[0] : null;
    }

    /** @return array{column: ?string, status: string} */
    public function resolve(string $placeholder): array
    {
        $key = XmlTemplate::key($placeholder);
        if (self::isAutomatic($placeholder)) {
            return ['column' => null, 'status' => self::AUTO];
        }
        if (array_key_exists($key, $this->saved)) {
            $column = $this->column($this->saved[$key]);
            if ($column !== null) {
                return ['column' => $column, 'status' => self::SAVED];
            }
            // a column can be chosen for one field only: the other name of the trainer gets it too
            $contact = self::isContact($placeholder) ? $this->contactColumn(true) : null;
            if ($contact !== null) {
                return ['column' => $contact, 'status' => self::EXACT];
            }
            if ($this->saved[$key] === '') {
                return ['column' => null, 'status' => self::hasAutomatic($placeholder) ? self::AUTO : self::MISSING];
            }
        }
        // automatic unless chosen explicitly: a column with the same name does not win
        if (self::hasAutomatic($placeholder)) {
            return ['column' => null, 'status' => self::AUTO];
        }
        $exact = $this->exact($placeholder);
        if ($exact !== null) {
            return ['column' => $exact, 'status' => self::EXACT];
        }
        $contact = self::isContact($placeholder) ? $this->contactColumn(false) : null;
        if ($contact !== null) {
            return ['column' => $contact, 'status' => self::EXACT];
        }
        $similar = $this->similar($placeholder);
        return $similar !== null
            ? ['column' => $similar, 'status' => self::SUGGESTED]
            : ['column' => null, 'status' => self::MISSING];
    }

    /**
     * Columns the letters use: saved and recognised ones (suggestions only
     * count after saving).
     *
     * @param list<string> $placeholders
     * @return array<string, string> placeholder name => column name
     */
    public function effective(array $placeholders): array
    {
        $map = [];
        $email = $this->resolveEmail();
        foreach ($placeholders as $name) {
            $r = $this->resolve($name);
            if ($r['column'] !== null && in_array($r['status'], [self::SAVED, self::EXACT], true)) {
                $map[$name] = $r['column'];
            } elseif ($email['status'] === self::SAVED && !$this->isSaved($name) && self::isEmailField($name)) {
                // [E-Mail] of the letter from the column of "E-Mail (Versand)"
                $map[$name] = (string) $email['column'];
            }
        }
        return $map;
    }

    /** The saved grouping column if it exists, else a suggestion (trainer e-mail, else company). */
    public function groupColumn(): ?string
    {
        return ($this->group !== null ? $this->column($this->group) : null) ?? self::suggestGroup($this->header);
    }

    /** @param list<string> $header */
    public static function suggestGroup(array $header): ?string
    {
        $roles = (new ColumnMatcher())->suggest($header);
        foreach ([StandardField::TRAINER_EMAIL, StandardField::COMPANY] as $wanted) {
            $index = array_search($wanted, $roles, true);
            if ($index !== false) {
                return $header[$index];
            }
        }
        return null;
    }

    /** Column with the same name (spaces, case and punctuation do not matter). */
    public function exact(string $placeholder): ?string
    {
        $key = ColumnMatcher::normalize($placeholder);
        foreach ($this->header as $column) {
            if ($key !== '' && ColumnMatcher::normalize($column) === $key) {
                return $column;
            }
        }
        return null;
    }

    /**
     * A column with the same meaning or containing the name, e.g. [Firma]
     * -> "Ausbildungsbetrieb". No fuzzy spelling match: it paired unrelated
     * names.
     */
    public function similar(string $placeholder): ?string
    {
        $matcher = new ColumnMatcher();
        $p = ColumnMatcher::normalize($placeholder);
        if ($p === '') {
            return null;
        }
        $role = $matcher->match($placeholder);
        if ($role !== null) {
            foreach ($this->header as $column) {
                if ($matcher->match($column) === $role) {
                    return $column;
                }
            }
        }
        foreach ($this->header as $column) {
            $c = ColumnMatcher::normalize($column);
            if ($c !== '' && min(strlen($p), strlen($c)) >= 4 && (str_contains($c, $p) || str_contains($p, $c))) {
                return $column;
            }
        }
        return null;
    }

    /**
     * Internal roles of the columns (index => field): guessed from the
     * names of the placeholders mapped to them, else from the column names.
     *
     * @param array<string, string> $effective placeholder name => column name
     */
    public function roles(array $effective): FieldMapping
    {
        $matcher = new ColumnMatcher();
        $roles = $matcher->suggest($this->header);
        foreach ($effective as $placeholder => $column) {
            $role = $matcher->match((string) $placeholder);
            $index = array_search($column, $this->header, true);
            if ($role === null || $index === false) {
                continue;
            }
            foreach ($roles as $i => $r) {
                if ($r === $role) {
                    $roles[$i] = null;
                }
            }
            $roles[$index] = $role;
        }
        // the trainer e-mail is always the column of "E-Mail (Versand)"
        foreach ($roles as $i => $r) {
            if ($r === StandardField::TRAINER_EMAIL) {
                $roles[$i] = null;
            }
        }
        $email = $this->emailColumn();
        $index = $email !== null ? array_search($email, $this->header, true) : false;
        if ($index !== false) {
            $roles[$index] = StandardField::TRAINER_EMAIL;
        }
        return new FieldMapping($roles);
    }

    /** Column of the header with this name (case and spaces do not matter). */
    private function column(string $name): ?string
    {
        $key = HeaderCheck::key($name);
        foreach ($this->header as $column) {
            if ($key !== '' && HeaderCheck::key($column) === $key) {
                return $column;
            }
        }
        return null;
    }
}
