<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

use Generator;
use ILIAS\Data\Factory as DataFactory;
use ILIAS\Data\Order;
use ILIAS\Data\Range;
use ILIAS\UI\Component\Component;
use ILIAS\UI\Component\Table\Action\Action;
use ILIAS\UI\Component\Table\Column\Column;
use ILIAS\UI\Component\Table\DataRetrieval;
use ILIAS\UI\Component\Table\DataRowBuilder;
use ILIAS\UI\URLBuilder;
use ILIAS\UI\URLBuilderToken;
use Psr\Http\Message\ServerRequestInterface;

/**
 * UI Data Table for a list of records held in memory, built like the core
 * tables (e.g. ilBiblLibraryTableGUI): the class is the DataRetrieval,
 * sorts and pages the records and adds row actions via URLBuilder.
 *
 * Text values are not escaped by the Data Table; use text() for them.
 */
final class ListTable implements DataRetrieval
{
    /** Query parameter suffix for the action and the row ids, e.g. "xsa_tpl_ids". */
    public const ACTION = 'action';
    public const IDS = 'ids';
    /** Session key prefix: row ids of a table in the order last shown (all pages). */
    private const SESSION_ORDER = 'xsa_list_order_';

    /** @var array<string, Action> */
    private array $actions = [];

    /**
     * @param array<string, Column>                                  $columns column id => column
     * @param list<array{id: string, data: array<string, mixed>, sort?: array<string, mixed>, disabled?: list<string>}> $records
     */
    public function __construct(
        private readonly string $id,
        private readonly string $title,
        private readonly array $columns,
        private readonly array $records,
        private readonly int $pageSize = 50
    ) {
    }

    /**
     * Adds a single-row action (shown in the row's action menu). The target
     * receives the row id as query parameter "<namespace>_ids[]".
     */
    public function withRowAction(string $actionId, string $label, string $ctrlLink, string $namespace): self
    {
        global $DIC;
        $uri = (new DataFactory())->uri(ILIAS_HTTP_PATH . '/' . $ctrlLink);
        /** @var URLBuilder $builder */
        /** @var URLBuilderToken $actionToken */
        /** @var URLBuilderToken $idsToken */
        [$builder, $actionToken, $idsToken] = (new URLBuilder($uri))->acquireParameters([$namespace], self::ACTION, self::IDS);
        $clone = clone $this;
        $clone->actions[$actionId] = $DIC->ui()->factory()->table()->action()->single(
            $label,
            $builder->withParameter($actionToken, $actionId),
            $idsToken
        );
        return $clone;
    }

    /**
     * Adds an action for one row AND for the selected rows (multi action,
     * core table action "standard"). Same parameters as withRowAction().
     */
    public function withStandardAction(string $actionId, string $label, string $ctrlLink, string $namespace): self
    {
        global $DIC;
        $uri = (new DataFactory())->uri(ILIAS_HTTP_PATH . '/' . $ctrlLink);
        /** @var URLBuilder $builder */
        /** @var URLBuilderToken $actionToken */
        /** @var URLBuilderToken $idsToken */
        [$builder, $actionToken, $idsToken] = (new URLBuilder($uri))->acquireParameters([$namespace], self::ACTION, self::IDS);
        $clone = clone $this;
        $clone->actions[$actionId] = $DIC->ui()->factory()->table()->action()->standard(
            $label,
            $builder->withParameter($actionToken, $actionId),
            $idsToken
        );
        return $clone;
    }

    public function render(?ServerRequestInterface $request = null): string
    {
        global $DIC;
        $table = $DIC->ui()->factory()->table()->data($this->title, $this->columns, $this)
            ->withId($this->id)
            ->withRange(new Range(0, max(1, $this->pageSize)))
            ->withRequest($request ?? $DIC->http()->request());
        if ($this->actions !== []) {
            $table = $table->withActions($this->actions);
        }
        return $DIC->ui()->renderer()->render($table);
    }

    public function getRows(
        DataRowBuilder $row_builder,
        array $visible_column_ids,
        Range $range,
        Order $order,
        ?array $filter_data,
        ?array $additional_parameters
    ): Generator {
        $records = $this->records;
        [$field, $direction] = $order->join([], static fn($ret, $key, $value) => [$key, $value]);
        if (isset($this->columns[$field])) {
            usort($records, static function (array $a, array $b) use ($field): int {
                $x = $a['sort'][$field] ?? $a['data'][$field] ?? '';
                $y = $b['sort'][$field] ?? $b['data'][$field] ?? '';
                if ($x instanceof Component || $y instanceof Component) {
                    return 0;
                }
                return is_string($x) && is_string($y) ? strnatcasecmp($x, $y) : $x <=> $y;
            });
            if ($direction === Order::DESC) {
                $records = array_reverse($records);
            }
        }
        // remembered for views that step through the rows (e.g. the record view of the check)
        \ilSession::set(self::SESSION_ORDER . $this->id, array_map(static fn(array $r) => (string) $r['id'], $records));
        foreach (array_slice($records, $range->getStart(), $range->getLength()) as $record) {
            $row = $row_builder->buildDataRow($record['id'], $record['data']);
            foreach ($record['disabled'] ?? [] as $actionId) {
                $row = $row->withDisabledAction($actionId);
            }
            yield $row;
        }
    }

    public function getTotalRowCount(?array $filter_data, ?array $additional_parameters): ?int
    {
        return count($this->records);
    }

    /**
     * Escapes a text for a cell and allows line breaks after "_", ".", "-"
     * and "/", so that long file names wrap instead of widening the table.
     */
    public static function text(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return (string) preg_replace('/([_.\-\/])(?=\S)/', '$1<wbr>', $escaped);
    }

    /** Escaped text with line breaks kept. */
    public static function multiline(string $value): string
    {
        return nl2br(self::text($value), false);
    }

    /**
     * Ids of the rows an action was triggered for (query of the table, or
     * the ticked rows of a posted grid).
     *
     * @return list<string>
     */
    public static function getRequestedIds(string $namespace): array
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $name = $namespace . URLBuilder::SEPARATOR . self::IDS;
        if (!$query->has($name)) {
            // ticked rows of a grid posted as "<namespace>_ids[]" (School\Gui\Sheet)
            $post = $DIC->http()->wrapper()->post();
            if (!$post->has($name)) {
                return [];
            }
            $query = $post;
        }
        $refinery = $DIC->refinery();
        return $query->retrieve($name, $refinery->byTrying([
            $refinery->kindlyTo()->listOf($refinery->kindlyTo()->string()),
            $refinery->custom()->transformation(static fn($v) => [(string) $v]),
        ]));
    }

    /**
     * Row ids of a table in the order (filter and sort) it was last shown.
     *
     * @return list<string>
     */
    public static function lastOrder(string $tableId): array
    {
        $ids = \ilSession::get(self::SESSION_ORDER . $tableId);
        return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
    }

    /**
     * Remembers an order of row ids for a list that is not a table (e.g. the
     * records of the check), read with lastOrder().
     *
     * @param list<string> $ids
     */
    public static function rememberOrder(string $tableId, array $ids): void
    {
        \ilSession::set(self::SESSION_ORDER . $tableId, array_values($ids));
    }

    /** The first requested row id as int, 0 if none. */
    public static function getRequestedId(string $namespace): int
    {
        return (int) (self::getRequestedIds($namespace)[0] ?? 0);
    }
}
