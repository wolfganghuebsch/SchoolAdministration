<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\UI\Html;

/**
 * One sub tab of the plugin configuration (see ConfigGroup). Commands have
 * the form "<sub tab id>_<action>"; the action "show" is the default.
 */
abstract class ConfigTab
{
    protected \ILIAS\DI\Container $dic;
    protected \ILIAS\UI\Factory $ui;
    protected \ILIAS\UI\Renderer $renderer;
    protected \ilCtrlInterface $ctrl;

    public function __construct(
        /** the plugin configuration or the tab "Verwaltung" of an object (ilSchoolAdministrationManageGUI) */
        protected readonly object $gui,
        protected readonly \ilSchoolAdministrationPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->renderer = $DIC->ui()->renderer();
        $this->ctrl = $DIC->ctrl();
    }

    abstract public function getId(): string;

    /** Returns the HTML for an action of this tab. */
    abstract public function execute(string $action): string;

    public function getLangKey(): string
    {
        return 'cfg_tab_' . $this->getId();
    }

    /**
     * Short intro text (lang key) shown above the content of the sub tab;
     * null if the tab shows its own intro.
     */
    public function getIntroKey(): ?string
    {
        return 'cfg_intro_' . $this->getId();
    }

    /** Actions that only show something and therefore need "read" only. */
    public function readActions(): array
    {
        return ['show'];
    }

    protected function cmd(string $action): string
    {
        return $this->getId() . '_' . $action;
    }

    protected function link(string $action): string
    {
        return $this->ctrl->getLinkTarget($this->gui, $this->cmd($action));
    }

    protected function formAction(string $action): string
    {
        return $this->ctrl->getFormAction($this->gui, $this->cmd($action));
    }

    protected function redirect(string $action): never
    {
        $this->ctrl->redirect($this->gui, $this->cmd($action));
        exit;
    }

    /** Integer query parameter, 0 if missing. */
    protected function queryInt(string $name): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->int()) : 0;
    }

    /** String query parameter, '' if missing. */
    protected function queryString(string $name): string
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : '';
    }

    protected function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    protected function lng(string $key): string
    {
        return $this->dic->language()->txt($key);
    }

    protected function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function success(string $langKey): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt($langKey), true);
    }

    protected function failure(string $message, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $message, $keep);
    }

    /** Standard form posting to "<tab>_save". */
    protected function form(array $inputs): StandardForm
    {
        return $this->ui->input()->container()->form()->standard($this->formAction('save'), $inputs);
    }

    /**
     * Binds the request to the form. Returns the data, or null if the
     * input is invalid (the form then shows the errors).
     */
    protected function readForm(StandardForm &$form): ?array
    {
        $form = $form->withRequest($this->dic->http()->request());
        $data = $form->getData();
        return is_array($data) ? $data : null;
    }

    protected function render(mixed $component): string
    {
        if ($component instanceof \ILIAS\UI\Component\Input\Container\Form\Form) {
            \SchoolAdministration\UI\Braces::protect($component);
        }
        return $this->renderer->render($component);
    }

    /** Status of a cron job of the plugin (active, last run, result), read from core table cron_job. */
    protected function cronStatus(string $jobId, string $title): string
    {
        $cron = (new \SchoolAdministration\Config\RetentionService(new \SchoolAdministration\Config\Settings(), $this->dic->database()))->getCronStatus($jobId);
        $html = '<h3>' . $this->e($title) . '</h3>';
        if ($cron === null || (int) $cron['job_status'] !== 1) {
            return $html . $this->render($this->ui->messageBox()->failure($this->txt('cfg_cron_inactive')));
        }
        $last = (int) ($cron['job_result_ts'] ?? 0);
        $message = (string) ($cron['job_result_message'] ?? '');
        $html .= '<p>' . $this->e(sprintf(
            $this->txt('cfg_privacy_cron_active'),
            $last > 0 ? date('d.m.Y H:i', $last) : '–'
        )) . '</p>';
        $failed = in_array(
            (int) ($cron['job_result_status'] ?? 0),
            [\ilCronJobResult::STATUS_CRASHED, \ilCronJobResult::STATUS_FAIL],
            true
        );
        if ($failed) {
            return $html . $this->render($this->ui->messageBox()->failure(sprintf(
                $this->txt('cron_last_error'),
                Html::e(\SchoolAdministration\Cron\CronRun::shortError($message))
            )));
        }
        return $message === '' ? $html : $html . '<p>' . $this->e($message) . '</p>';
    }

    protected function info(string $text): string
    {
        return $this->render($this->ui->messageBox()->info($text));
    }

    /**
     * List of all global roles to tick (no typing needed).
     *
     * @param array<int, string> $roles    role id => title
     * @param list<int>          $selected role ids
     */
    protected function roleSelect(string $label, array $roles, array $selected, ?string $byline = null): \ILIAS\UI\Component\Input\Field\MultiSelect
    {
        $options = [];
        foreach ($roles as $id => $title) {
            $options[(string) $id] = Html::e($title);
        }
        return $this->ui->input()->field()->multiSelect($label, $options, $byline)
            ->withValue(array_map('strval', $selected));
    }

    /**
     * Role ids from a roleSelect() value.
     *
     * @return list<int>
     */
    protected function selectedRoleIds(mixed $value): array
    {
        return array_values(array_map('intval', is_array($value) ? $value : []));
    }

    /** Tag input for objects encoded with LabeledId. */
    protected function tagInput(string $label, array $suggestions, array $value, ?string $byline = null, int $max = 0): \ILIAS\UI\Component\Input\Field\Tag
    {
        $tag = $this->ui->input()->field()->tag($label, $suggestions, $byline)
            ->withUserCreatedTagsAllowed(false)
            ->withTagMaxLength(255)
            ->withValue($value);
        return $max > 0 ? $tag->withMaxTags($max) : $tag;
    }
}
