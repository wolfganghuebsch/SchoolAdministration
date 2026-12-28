<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\PromoRisk\Data\PrTexts;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Gefährdung der Versetzung › Textbausteine: every text that
 * ends up in the letter and is not in the Word template (address words,
 * salutations, reference suffix, crosses, subject list). Default from the
 * language file until changed; "Reset" brings it back.
 */
final class TextsTab extends ConfigTab
{
    private const NS = 'xsa_prtb';
    private const PARAM = 'pr_tb';

    public function getId(): string
    {
        return 'prtexts';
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

    private function texts(): PrTexts
    {
        return new PrTexts($this->dic->database(), $this->plugin);
    }

    private function show(): string
    {
        $texts = $this->texts();
        $records = [];
        foreach (PrTexts::KEYS as $i => $key) {
            $changed = $texts->isChanged($key);
            $records[] = [
                'id' => $key,
                'data' => [
                    'title' => ListTable::text($this->txt('pr_tb_title_' . $key)),
                    'text' => ListTable::text(mb_strimwidth(str_replace("\n", ' ', $texts->get($key)), 0, 90, '…')),
                    'state' => ListTable::text($this->txt($changed ? 'abs_tb_changed' : 'abs_tb_default')),
                ],
                'sort' => ['title' => sprintf('%03d', $i)],
                'disabled' => $changed ? [] : ['reset'],
            ];
        }
        $column = $this->ui->table()->column();
        return Intro::html($this->plugin, 'pr_cfg_texts_info') . (new ListTable('xsa_pr_texts', $this->txt('cfg_tab_prtexts'), [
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
        if (!in_array($key, PrTexts::KEYS, true)) {
            $this->redirect('show');
        }
        return $key;
    }

    private function buildForm(string $key): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $texts = $this->texts();
        $field = $this->ui->input()->field();
        $info = sprintf($this->txt('abs_tb_default_is'), $texts->defaultText($key));
        $input = $field->text($this->txt('pr_tb_title_' . $key), $info)->withMaxLength(500);
        $this->ctrl->setParameter($this->gui, self::PARAM, $key);
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'block' => $field->section(['text' => $input->withValue($texts->get($key))], $this->txt('cfg_tab_prtexts')),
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
