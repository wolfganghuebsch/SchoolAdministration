<?php

declare(strict_types=1);

namespace SchoolAdministration\Help\Gui;

use SchoolAdministration\Config\PluginName;
use SchoolAdministration\Help\HelpBook;
use SchoolAdministration\Help\HelpSection;
use SchoolAdministration\Help\HelpTopic;
use SchoolAdministration\Module\ModuleRegistry;

/**
 * The help as in any program (user message 2026-12-28): topics on the left,
 * text on the right, a search on top; beside it the example scenarios with
 * pictures. Used by the object and by the plugin administration; only reads.
 */
final class HelpPage
{
    public const PARAM_BOOK = 'xsa_help_book';
    public const PARAM_TOPIC = 'xsa_help';
    private const PARAM_SEARCH = 'xsa_help_q';
    private const MAX_SEARCH = 100;
    private const SNIPPET = 160;

    private \ILIAS\DI\Container $dic;
    private string $lang;

    /**
     * @param object $gui     the GUI class of $cmd
     * @param bool   $admin   with the topics for the administration
     */
    public function __construct(private readonly object $gui, private readonly string $cmd, private readonly \ilSchoolAdministrationPlugin $plugin, private readonly bool $admin)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->lang = $DIC->language()->getLangKey() === 'de' ? 'de' : 'en';
    }

    /** @param string $back link of the back tab */
    public function render(string $back): string
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/help.css');
        $scenarios = $this->query(self::PARAM_BOOK) === HelpBook::SCENARIOS;
        $tabs = $this->dic->tabs();
        $tabs->clearTargets();
        $tabs->setBackTarget($this->dic->language()->txt('back'), $back);
        $tabs->addTab(HelpBook::HELP, $this->plugin->txt('help_button'), $this->link(HelpBook::HELP));
        $tabs->addTab(HelpBook::SCENARIOS, $this->plugin->txt('help_scenarios'), $this->link(HelpBook::SCENARIOS));
        $tabs->activateTab($scenarios ? HelpBook::SCENARIOS : HelpBook::HELP);

        $book = $this->book($scenarios ? HelpBook::SCENARIOS : HelpBook::HELP);
        $topic = $book->topic($this->query(self::PARAM_TOPIC));
        if ($scenarios) {
            return '<div class="xsa-help">' . ($topic === null ? $this->cards($book) : $this->scenario($topic)) . '</div>';
        }
        $term = mb_substr(trim($this->query(self::PARAM_SEARCH)), 0, self::MAX_SEARCH);
        if ($term === '') {
            $topic ??= $book->topics[0] ?? null;
        }
        return '<div class="xsa-help">' . $this->searchForm($term)
            . '<div class="xsa-help-cols">' . $this->nav($book, $term === '' ? $topic?->id : null)
            . '<div class="xsa-help-text">' . ($term !== '' ? $this->results($book, $term) : ($topic !== null ? $this->topic($topic) : '')) . '</div></div></div>';
    }

    private function book(string $book): HelpBook
    {
        return HelpBook::load($book, $this->lang, PluginName::fill(...))->visible($this->admin, static fn(string $id): bool => ModuleRegistry::isEnabled($id));
    }

    // ---------------------------------------------------------------------
    // Help
    // ---------------------------------------------------------------------

    private function searchForm(string $term): string
    {
        // a search by GET: its page can be reloaded and has a way back; the fields of the link as hidden fields
        [$path, $query] = array_pad(explode('?', $this->link(HelpBook::HELP), 2), 2, '');
        parse_str($query, $fields);
        $hidden = '';
        foreach ($fields as $name => $value) {
            if (is_string($value)) {
                $hidden .= '<input type="hidden" name="' . $this->e((string) $name) . '" value="' . $this->e($value) . '">';
            }
        }
        $label = $this->e($this->plugin->txt('help_search'));
        return '<form class="xsa-help-search" role="search" method="get" action="' . $this->e($path) . '">' . $hidden
            . '<input type="search" class="form-control" name="' . self::PARAM_SEARCH . '" maxlength="' . self::MAX_SEARCH . '" value="' . $this->e($term) . '" aria-label="' . $label . '" placeholder="' . $label . '">'
            . '<button type="submit" class="btn btn-default">' . $this->e($this->dic->language()->txt('search')) . '</button></form>';
    }

    private function nav(HelpBook $book, ?string $active): string
    {
        $html = '';
        $group = null;
        foreach ($book->topics as $topic) {
            if ($topic->group !== $group) {
                $html .= ($group === null ? '' : '</ul>') . '<h2>' . $this->e($topic->group) . '</h2><ul>';
                $group = $topic->group;
            }
            $html .= '<li><a href="' . $this->e($this->link(HelpBook::HELP, $topic->id)) . '"' . ($topic->id === $active ? ' aria-current="page"' : '') . '>' . $this->e($topic->title) . '</a></li>';
        }
        return '<nav class="xsa-help-nav" aria-label="' . $this->e($this->plugin->txt('help_topics')) . '">' . $html . ($group === null ? '' : '</ul>') . '</nav>';
    }

    private function topic(HelpTopic $topic): string
    {
        $html = '<h2>' . $this->e($topic->title) . '</h2>';
        foreach ($topic->sections as $section) {
            $html .= $section->title === ''
                ? $this->blocks($section)
                : '<section id="' . $this->e($section->id) . '"><h3>' . $this->e($section->title) . '</h3>' . $this->blocks($section) . '</section>';
        }
        // the scenario of the same module or subject
        $scenario = $this->book(HelpBook::SCENARIOS)->topic($topic->id);
        if ($scenario !== null) {
            $html .= '<p><a class="btn btn-default" href="' . $this->e($this->link(HelpBook::SCENARIOS, $scenario->id)) . '">'
                . $this->e(sprintf($this->plugin->txt('help_to_scenario'), $scenario->title)) . '</a></p>';
        }
        return $html;
    }

    private function results(HelpBook $book, string $term): string
    {
        $hits = $book->search($term);
        $html = '<h2>' . $this->e(sprintf($this->plugin->txt('help_results'), $term)) . '</h2>';
        if ($hits === []) {
            return $html . '<p>' . $this->e($this->plugin->txt('help_no_results')) . '</p>';
        }
        $html .= '<ul class="xsa-help-hits">';
        foreach ($hits as ['topic' => $topic, 'section' => $section]) {
            $plain = $section->plain();
            $html .= '<li><a href="' . $this->e($this->link(HelpBook::HELP, $topic->id, $section->id)) . '">'
                . $this->e($topic->title . ($section->title !== '' ? ' › ' . $section->title : '')) . '</a><span>'
                . $this->e(mb_strlen($plain) > self::SNIPPET ? mb_substr($plain, 0, self::SNIPPET) . '…' : $plain) . '</span></li>';
        }
        return $html . '</ul>';
    }

    // ---------------------------------------------------------------------
    // Scenarios
    // ---------------------------------------------------------------------

    private function cards(HelpBook $book): string
    {
        $html = '<p>' . $this->e($this->plugin->txt('help_scenarios_info')) . '</p><ul class="xsa-help-cards">';
        foreach ($book->topics as $topic) {
            $html .= '<li><a href="' . $this->e($this->link(HelpBook::SCENARIOS, $topic->id)) . '"><b>' . $this->e($topic->title) . '</b><span>'
                . $this->e($topic->summary()) . '</span></a></li>';
        }
        return $html . '</ul>';
    }

    private function scenario(HelpTopic $topic): string
    {
        $html = '<div class="xsa-help-scenario"><p><a href="' . $this->e($this->link(HelpBook::SCENARIOS)) . '">‹ ' . $this->e($this->plugin->txt('help_all_scenarios')) . '</a></p>'
            . '<h2>' . $this->e($topic->title) . '</h2>';
        $number = 0;
        foreach ($topic->sections as $section) {
            $html .= $section->title === ''
                ? $this->blocks($section)
                : '<section id="' . $this->e($section->id) . '"><h3><span>' . ++$number . '</span>' . $this->e($section->title) . '</h3>' . $this->blocks($section) . '</section>';
        }
        return $html . '</div>';
    }

    // ---------------------------------------------------------------------
    // Text
    // ---------------------------------------------------------------------

    private function blocks(HelpSection $section): string
    {
        $html = '';
        foreach ($section->blocks as $block) {
            $items = implode('', array_map(fn(string $i): string => '<li>' . $this->bold($i) . '</li>', $block['items'] ?? []));
            $html .= match ($block['type']) {
                'steps' => '<ol>' . $items . '</ol>',
                'list' => '<ul>' . $items . '</ul>',
                'note' => '<p class="xsa-help-note"><b>' . $this->e($this->plugin->txt('help_note')) . '</b> ' . $this->bold($block['text']) . '</p>',
                'image' => $this->image($block['file'], $block['text']),
                default => '<p>' . $this->bold($block['text']) . '</p>',
            };
        }
        return $html;
    }

    private function image(string $file, string $alt): string
    {
        $path = '/resources/help/img/' . $this->lang . '/' . $file;
        $size = @getimagesize(dirname(__DIR__, 3) . $path);
        if ($size === false) {
            return '';
        }
        // getDirectory() is a path of the server; the web server knows it from "Customizing/" on
        $directory = $this->plugin->getDirectory();
        $url = $this->e(substr($directory, (int) strpos($directory, 'Customizing/')) . $path . '?v=' . $this->plugin->getVersion());
        // the picture alone in a new tab, to zoom in
        return '<a class="xsa-help-img" href="' . $url . '" target="_blank" rel="noopener"><img src="' . $url . '" alt="' . $this->e($alt) . '" width="' . $size[0] . '" height="' . $size[1] . '" loading="lazy"></a>';
    }

    private function bold(string $text): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $this->e($text));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function link(string $book, ?string $topic = null, string $anchor = ''): string
    {
        $ctrl = $this->dic->ctrl();
        $ctrl->setParameter($this->gui, self::PARAM_BOOK, $book === HelpBook::SCENARIOS ? $book : null);
        $ctrl->setParameter($this->gui, self::PARAM_TOPIC, $topic);
        $link = $ctrl->getLinkTarget($this->gui, $this->cmd, $anchor);
        $ctrl->setParameter($this->gui, self::PARAM_BOOK, null);
        $ctrl->setParameter($this->gui, self::PARAM_TOPIC, null);
        return $link;
    }

    private function query(string $name): string
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->byTrying([
            $this->dic->refinery()->kindlyTo()->string(),
            $this->dic->refinery()->always(''),
        ])) : '';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
