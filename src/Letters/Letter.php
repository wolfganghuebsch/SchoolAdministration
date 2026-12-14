<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Values of one letter: placeholder name => value, plus one value set per
 * repetition of the block [AZUBIS_ANFANG] ... [AZUBIS_ENDE] (trainees).
 */
final class Letter
{
    /** @var array<string, string> */
    private array $values = [];
    /** @var list<array<string, string>> */
    private array $items = [];

    /**
     * @param array<string, string> $values
     * @param list<array<string, string>> $items
     */
    public function __construct(array $values, array $items = [], public readonly string $label = '')
    {
        $this->values = self::normalize($values);
        $this->items = array_map([self::class, 'normalize'], $items);
    }

    /** Value of a field; an automatic field also under its alias or older name. */
    public function lookup(string $name): ?string
    {
        $value = $this->values[XmlTemplate::key($name)] ?? null;
        if ($value === null) {
            $field = Placeholders::canonical($name);
            $value = $field !== null ? $this->values[XmlTemplate::key($field)] ?? null : null;
        }
        return $value;
    }

    /** @return list<callable(string): ?string> */
    public function itemLookups(): array
    {
        return array_map(
            static fn(array $item) => static fn(string $name): ?string => $item[XmlTemplate::key($name)] ?? null,
            $this->items
        );
    }

    /** @return array<string, string> */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function normalize(array $values): array
    {
        $result = [];
        foreach ($values as $name => $value) {
            $key = XmlTemplate::key((string) $name);
            if ($key !== '' && !isset($result[$key])) {
                $result[$key] = (string) $value;
            }
        }
        return $result;
    }
}
