<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Administration › General › Bildungsgänge (user decision 2026-12-16):
 * the education programmes of the school, each with its format of the
 * class master data. Every object (one class) chooses its programme; the
 * upload of the class master data uses its format, Absentismus its
 * procedure steps (Modules › Absentismus › Verfahrensschritte). Also here,
 * before the modules (user decision 2026-12-16): its grade scale (proposed
 * for a new Notenabfrage) and its risk levels (Gefährdung der Versetzung),
 * each only while its module is switched on.
 */
final class TracksTab extends ConfigTab
{
    private const NS = 'xsa_track';
    private const PARAM = 'xsa_track_id';

    public function getId(): string
    {
        return 'tracks';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'edit' => $this->edit(),
            'save' => $this->save(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function forms(): SchoolFormRepository
    {
        return new SchoolFormRepository($this->dic->database());
    }

    private function profiles(): ExportProfileRepository
    {
        return new ExportProfileRepository($this->dic->database());
    }

    /** @return array<int, int> programme id => number of objects (classes) using it */
    private function usage(): array
    {
        $set = $this->dic->database()->query('SELECT school_form_id, COUNT(*) cnt FROM xsa_data WHERE school_form_id > 0 GROUP BY school_form_id');
        $usage = [];
        while ($row = $this->dic->database()->fetchAssoc($set)) {
            $usage[(int) $row['school_form_id']] = (int) $row['cnt'];
        }
        return $usage;
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'cfg_tracks_info');
        $add = $this->ui->button()->standard($this->txt('abs_form_add'), $this->link('edit'));
        $forms = $this->forms()->all();
        if ($forms === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('abs_forms_none'))->withButtons([$add]));
        }
        $usage = $this->usage();
        $records = [];
        foreach ($forms as $id => $title) {
            $records[] = [
                'id' => (string) $id,
                'data' => [
                    'title' => ListTable::text($title),
                    'profile' => ListTable::text($this->profiles()->get($this->forms()->profileId($id))?->title ?? '–'),
                    'classes' => ListTable::text((string) ($usage[$id] ?? 0)),
                ],
                'sort' => ['title' => $title],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . $this->render($add) . (new ListTable('xsa_tracks', $this->txt('abs_school_forms'), [
            'title' => $column->text($this->txt('abs_form_title')),
            'profile' => $column->text($this->txt('abs_form_profile')),
            'classes' => $column->text($this->txt('cfg_tracks_classes')),
        ], $records))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS)
            ->render();
    }

    private function requestedId(): int
    {
        $id = ListTable::getRequestedId(self::NS);
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM);
        return $this->forms()->title($id) !== null ? $id : 0;
    }

    private function editForm(int $id): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::PARAM, $id);
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $profiles = [];
        foreach ($this->profiles()->all() as $p) {
            $profiles[(string) $p->id] = Html::e($p->title);
        }
        $current = $id > 0 ? (string) $this->forms()->profileId($id) : '';
        $more = [];
        if (\SchoolAdministration\Module\ModuleRegistry::isEnabled(\SchoolAdministration\Modules\Grades\GradesModule::ID)) {
            \SchoolAdministration\Modules\Grades\Data\GradeDefaults::ensure($this->dic->database(), $this->plugin);
            $scales = [];
            foreach ((new \SchoolAdministration\Modules\Grades\Data\ScaleRepository($this->dic->database()))->all() as $scale) {
                $scales[(string) $scale->id] = Html::e($scale->title);
            }
            $scale = $id > 0 ? (string) $this->forms()->scaleId($id) : '';
            $more['scale'] = $field->select($this->txt('cfg_track_scale'), $scales, $this->txt('cfg_track_scale_info'))
                ->withValue(isset($scales[$scale]) ? $scale : null);
        }
        if (\SchoolAdministration\Module\ModuleRegistry::isEnabled(\SchoolAdministration\Modules\PromoRisk\PromoRiskModule::ID)) {
            $kind = $field->radio($this->txt('cfg_track_kind'), $this->txt('cfg_track_kind_info'));
            foreach ([FullTime::AUTO => 'auto', FullTime::FULL_TIME => 'full', FullTime::VOCATIONAL => 'vocational'] as $value => $key) {
                $kind = $kind->withOption((string) $value, $this->txt('cfg_track_kind_' . $key), $key === 'auto' ? $this->txt('cfg_track_kind_auto_info') : null);
            }
            $more['kind'] = $kind->withValue((string) ($id > 0 ? $this->forms()->kind($id) : FullTime::AUTO));
            $levels = (new \SchoolAdministration\Modules\PromoRisk\Data\LevelRepository($this->dic->database(), $this->plugin));
            $more['levels'] = $field->textarea($this->txt('pr_levels'), $this->txt('pr_levels_info'))
                ->withValue(\SchoolAdministration\Modules\PromoRisk\Data\RiskLevel::lines($id > 0 ? $levels->forTrack($id) : $levels->defaults()));
        }
        return $this->ui->input()->container()->form()->standard($action, [
            'form' => $field->section([
                'title' => $field->text($this->txt('abs_form_title'), $this->txt('abs_form_title_info'))->withRequired(true)
                    ->withMaxLength(255)->withValue($id > 0 ? (string) $this->forms()->title($id) : ''),
                // optional: a programme is linked with at most one format, a format with any number of programmes
                'profile' => $field->select($this->txt('abs_form_profile'), $profiles, $this->txt('abs_form_profile_info'))
                    ->withValue(isset($profiles[$current]) ? $current : null),
            ] + $more, $this->txt($id > 0 ? 'abs_form_edit' : 'abs_form_add')),
        ]);
    }

    private function edit(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $this->dic->tabs()->setBackTarget($this->txt('abs_back_forms'), $this->link('show'));
        return $this->render($form ?? $this->editForm($this->requestedId()));
    }

    private function save(): string
    {
        $id = $this->requestedId();
        $form = $this->editForm($id);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->edit($form);
        }
        $levels = null;
        if (array_key_exists('levels', $data['form'])) {
            $parsed = \SchoolAdministration\Modules\PromoRisk\Data\RiskLevel::parseLines((string) $data['form']['levels']);
            if ($parsed['errors'] !== [] || $parsed['levels'] === []) {
                $this->failure($this->e(sprintf($this->txt('pr_levels_invalid'), implode('; ', $parsed['errors']) ?: '–')));
                return $this->edit($form);
            }
            $levels = $parsed['levels'];
        }
        $id = $this->forms()->save($id, (string) $data['form']['title']);
        $this->forms()->setProfile($id, (int) ($data['form']['profile'] ?? 0));
        if (array_key_exists('scale', $data['form'])) {
            $this->forms()->setScale($id, (int) ($data['form']['scale'] ?? 0));
        }
        if (array_key_exists('kind', $data['form'])) {
            $this->forms()->setKind($id, (int) ($data['form']['kind'] ?? FullTime::AUTO));
        }
        if ($levels !== null) {
            (new \SchoolAdministration\Modules\PromoRisk\Data\LevelRepository($this->dic->database(), $this->plugin))->save($id, $levels);
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $id = $this->requestedId();
        if ($id === 0) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $id);
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('abs_form_confirm_delete'));
        $classes = $this->usage()[$id] ?? 0;
        $confirm->addItem('id', (string) $id, $this->e((string) $this->forms()->title($id)) . ' (' . $this->e($this->txt('cfg_tracks_classes')) . ': ' . $classes . ')');
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $id = $this->requestedId();
        if ($id > 0) {
            $this->forms()->delete($id, new StageRepository($this->dic->database()));
            // Gefährdung der Versetzung: levels, texts and templates of the programme
            \SchoolAdministration\Modules\PromoRisk\PromoRiskModule::deleteTrack($this->dic->database(), $id);
            $this->dic->database()->manipulateF('UPDATE xsa_data SET school_form_id = 0 WHERE school_form_id = %s', ['integer'], [$id]);
            $this->success('abs_deleted');
        }
        $this->redirect('show');
    }
}
