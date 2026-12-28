<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Absentismus › Text blocks: every text that ends up in a letter
 * or a mail (address words, salutations, reference, headings, mail texts).
 * Default from the language file until changed; "Reset" brings it back.
 */
final class TextsTab extends ConfigTab
{
    private const NS = 'xsa_abstb';
    private const PARAM = 'abs_tb';

    public function getId(): string
    {
        return 'abstexts';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'edit' => $this->render($this->buildForm($this->requireKey())),
            'save' => $this->save(),
            'reset' => $this->reset(),
            default => $this->show(),
        };
    }

    private function blocks(): TextBlocks
    {
        return new TextBlocks($this->dic->database(), $this->plugin);
    }

    private function show(): string
    {
        $blocks = $this->blocks();
        $records = [];
        foreach (TextBlocks::KEYS as $i => $key) {
            $changed = $blocks->isChanged($key);
            $records[] = [
                'id' => $key,
                'data' => [
                    'title' => ListTable::text($this->txt('abs_tb_title_' . $key)),
                    'text' => ListTable::text(mb_strimwidth(str_replace("\n", ' ', $blocks->get($key)), 0, 90, '…')),
                    'state' => ListTable::text($this->txt($changed ? 'abs_tb_changed' : 'abs_tb_default')),
                ],
                'sort' => ['title' => sprintf('%03d', $i)],
                'disabled' => $changed ? [] : ['reset'],
            ];
        }
        $column = $this->ui->table()->column();
        return Intro::html($this->plugin, 'abs_cfg_texts_info') . (new ListTable('xsa_abs_texts', $this->txt('cfg_tab_abstexts'), [
            'title' => $column->text($this->txt('abs_tb_col_title')),
            'text' => $column->text($this->txt('abs_tb_col_text')),
            'state' => $column->text($this->txt('abs_tb_col_state')),
        ], $records, 100))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('reset', $this->txt('abs_tb_reset'), $this->link('reset'), self::NS)
            ->render();
    }

    private function requireKey(): string
    {
        $key = (string) (ListTable::getRequestedIds(self::NS)[0] ?? '');
        if ($key === '') {
            $key = $this->queryString(self::PARAM);
        }
        if (!in_array($key, TextBlocks::KEYS, true)) {
            $this->redirect('show');
        }
        return $key;
    }

    private function buildForm(string $key): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $blocks = $this->blocks();
        $field = $this->ui->input()->field();
        $info = $this->txt('abs_tb_info_' . $key) . ' ' . sprintf($this->txt('abs_tb_default_is'), $blocks->defaultText($key));
        $input = in_array($key, TextBlocks::MULTILINE, true)
            ? $field->textarea($this->txt('abs_tb_title_' . $key), $info)
            : $field->text($this->txt('abs_tb_title_' . $key), $info)->withMaxLength(500);
        $this->ctrl->setParameter($this->gui, self::PARAM, $key);
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'block' => $field->section(['text' => $input->withValue($blocks->get($key))], $this->txt('cfg_tab_abstexts')),
        ]);
    }

    private function save(): string
    {
        $key = $this->requireKey();
        $form = $this->buildForm($key);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $blocks = $this->blocks();
        $text = (string) ($data['block']['text'] ?? '');
        // the default text itself is not stored: it follows the language file
        $text === $blocks->defaultText($key) ? $blocks->reset($key) : $blocks->set($key, $text);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function reset(): string
    {
        $this->blocks()->reset($this->requireKey());
        $this->success('abs_tb_reset_done');
        $this->redirect('show');
    }
}
