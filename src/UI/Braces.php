<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Placeholders like {Klasse} in the fields of a form. The ILIAS templates take
 * {word} for a variable of their own and remove it: the field then showed the
 * text without its placeholders, and saving the page lost them. As HTML
 * entities the browser shows them again (the UI framework does not encode an
 * entity twice).
 */
final class Braces
{
    public static function encode(string $text): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], $text);
    }

    /**
     * To call right before a form is rendered, also after a refused input. The
     * UI framework has no way to change the inputs of a finished form, hence
     * the access to their properties; if one is missing, nothing happens.
     */
    public static function protect(object $component): void
    {
        foreach (['value', 'byline'] as $name) {
            if (!property_exists($component, $name)) {
                continue;
            }
            $property = new \ReflectionProperty($component, $name);
            $text = $property->isInitialized($component) ? $property->getValue($component) : null;
            if (is_string($text) && str_contains($text, '{')) {
                $property->setValue($component, self::encode($text));
            }
        }
        if (method_exists($component, 'getInputs')) {
            foreach ($component->getInputs() as $input) {
                self::protect($input);
            }
        }
    }
}
