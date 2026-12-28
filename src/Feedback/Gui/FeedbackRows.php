<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback\Gui;

use SchoolAdministration\Feedback\Feedback;

/**
 * Lists of messages (styles: templates/css/feedback.css). Takes plain text
 * and escapes it; only $button is HTML.
 */
final class FeedbackRows
{
    public const POST_IDS = 'xsa_fb_ids';

    public static function e(string $value): string
    {
        // ILIAS templates drop "{Word}" from a text
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** @param list<string> $rows */
    public static function list(array $rows): string
    {
        return '<ul class="xsa-fb-list">' . implode('', array_map(static fn(string $r): string => '<li>' . $r . '</li>', $rows)) . '</ul>';
    }

    /** A message of the person herself with the answer. */
    public static function own(Feedback $f, string $detail, string $state, string $answer): string
    {
        // only the administration has something to do with a new one
        $colour = $f->state === Feedback::NEW ? Feedback::READ : $f->state;
        return '<div class="xsa-fb-text"><b>' . self::e($f->title()) . '</b><small>' . self::e($detail) . '</small>'
            . ($answer !== '' ? '<p>' . nl2br(self::e($answer), false) . '</p>' : '')
            . '</div>' . self::state($colour, $state);
    }

    /** A message in the administration: tick box, text, state, "Öffnen". */
    public static function admin(Feedback $f, string $detail, string $state, string $button): string
    {
        return '<label><input type="checkbox" name="' . self::POST_IDS . '[]" value="' . $f->id . '">'
            . '<span class="xsa-fb-text"><b>' . self::e($f->title()) . '</b><small>' . self::e($detail) . '</small></span></label>'
            . self::state($f->state, $state) . $button;
    }

    private static function state(string $state, string $label): string
    {
        return '<span class="xsa-fb-state xsa-fb-' . self::e($state) . '">' . self::e($label) . '</span>';
    }
}
