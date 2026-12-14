<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Delete confirmation as a core property form: the question, what is
 * deleted (with hidden ids), optionally the checkbox "Notify the persons
 * concerned by e-mail" (preset from the administration; only for this one delete), and ONE row of
 * buttons "Delete" / "Cancel" at the bottom (ilConfirmationGUI shows two).
 */
final class DeleteForm
{
    public const POST_NOTIFY = 'xsa_notify';

    /**
     * @param list<array{name: string, value: string, label: string}> $items hidden values with their visible label
     */
    public static function build(
        \ilPlugin $plugin,
        string $formAction,
        string $deleteCmd,
        string $cancelCmd,
        string $question,
        array $items,
        bool $withNotify
    ): \ilPropertyFormGUI {
        global $DIC;
        $lng = $DIC->language();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($formAction);
        $form->setTitle($lng->txt('delete'));
        $form->setDescription($question);
        $form->setShowTopButtons(false);
        if ($items !== []) {
            $list = new \ilCustomInputGUI('', 'xsa_delete_items');
            $html = '<ul>';
            foreach ($items as $item) {
                $html .= '<li>' . self::e($item['label'])
                    . '<input type="hidden" name="' . self::e($item['name']) . '" value="' . self::e($item['value']) . '" /></li>';
            }
            $list->setHtml($html . '</ul>');
            $form->addItem($list);
        }
        if ($withNotify) {
            $notify = new \ilCheckboxInputGUI($plugin->txt('del_notify'), self::POST_NOTIFY);
            $notify->setInfo($plugin->txt('del_notify_info'));
            // preset from the plugin administration (Accounts › defaults)
            $notify->setChecked((new \SchoolAdministration\Config\AccountDefaults())->deleteMail());
            $notify->setValue('1');
            $form->addItem($notify);
        }
        $form->addCommandButton($deleteCmd, $lng->txt('delete'));
        $form->addCommandButton($cancelCmd, $lng->txt('cancel'));
        return $form;
    }

    /** Was "Notify by e-mail" ticked in the posted form? (Unticked checkboxes are not posted.) */
    public static function notifyRequested(): bool
    {
        global $DIC;
        $post = $DIC->http()->wrapper()->post();
        return $post->has(self::POST_NOTIFY)
            && $post->retrieve(self::POST_NOTIFY, $DIC->refinery()->kindlyTo()->string()) === '1';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
