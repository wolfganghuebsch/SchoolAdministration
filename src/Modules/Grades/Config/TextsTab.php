<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Grades\Data\GradeTexts;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Notenabfrage › Mailtexte: the invitation and the reminder.
 * The class teacher gets them as a proposal and may change them before
 * sending. Default from the language file until changed; "Reset" brings
 * it back.
 */
final class TextsTab extends ConfigTab
{
    private const NS = 'xsa_grdtb';
    private const PARAM = 'grd_tb';

    public function getId(): string
    {
        return 'grdtexts';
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

    private function texts(): GradeTexts
    {
        return new GradeTexts($this->dic->database(), $this->plugin);
    }

    private function show(): string
    {
        $texts = $this->texts();
        $records = [];
        foreach (GradeTexts::KEYS as $i => $key) {
            $changed = $texts->isChanged($key);
            $records[] = [
                'id' => $key,
                'data' => [
                    'title' => ListTable::text($this->txt('grd_tb_title_' . $key)),
                    'text' => ListTable::text(mb_strimwidth(str_replace("\n", ' ', $texts->get($key)), 0, 90, '…')),
                    'state' => ListTable::text($this->txt($changed ? 'abs_tb_changed' : 'abs_tb_default')),
                ],
                'sort' => ['title' => sprintf('%03d', $i)],
                'disabled' => $changed ? [] : ['reset'],
            ];
        }
        $column = $this->ui->table()->column();
        return Intro::html($this->plugin, 'grd_cfg_texts_info') . (new ListTable('xsa_grd_texts', $this->txt('cfg_tab_grdtexts'), [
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
        if (!in_array($key, GradeTexts::KEYS, true)) {
            $this->redirect('show');
        }
        return $key;
    }

    private function buildForm(string $key): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $texts = $this->texts();
        $field = $this->ui->input()->field();
        $info = $this->txt('grd_tb_placeholders') . ' ' . sprintf($this->txt('abs_tb_default_is'), $texts->defaultText($key));
        $input = in_array($key, GradeTexts::MULTILINE, true)
            ? $field->textarea($this->txt('grd_tb_title_' . $key), $info)
            : $field->text($this->txt('grd_tb_title_' . $key), $info)->withMaxLength(500);
        $this->ctrl->setParameter($this->gui, self::PARAM, $key);
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'block' => $field->section(['text' => $input->withValue($texts->get($key))], $this->txt('cfg_tab_grdtexts')),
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
        $texts = $this->texts();
        $text = (string) ($data['block']['text'] ?? '');
        // the default text itself is not stored: it follows the language file
        $text === $texts->defaultText($key) ? $texts->reset($key) : $texts->set($key, $text);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function reset(): string
    {
        $this->texts()->reset($this->requireKey());
        $this->success('abs_tb_reset_done');
        $this->redirect('show');
    }
}
