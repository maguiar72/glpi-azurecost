<?php

namespace GlpiPlugin\Azurecost;

use NotificationTarget;

/** Notification target of the plugin alerts: event "alert", tags ##azurecost.*##. */
class NotificationTargetAlert extends NotificationTarget
{
    public function getEvents()
    {
        return ['alert' => __('Azure Cost alert', 'azurecost')];
    }

    public function addDataForTemplate($event, $options = [])
    {
        global $CFG_GLPI;

        $fields = $this->obj->fields;
        $kinds = self::kinds();
        $this->data['##azurecost.title##'] = (string) $fields['name'];
        $this->data['##azurecost.message##'] = (string) $fields['message'];
        $this->data['##azurecost.kind##'] = $kinds[$fields['kind']] ?? (string) $fields['kind'];
        $this->data['##azurecost.date##'] = \Html::convDateTime($fields['date_creation']);
        $this->data['##azurecost.organization##'] = (string) Config::get('organization');
        $this->data['##azurecost.url##'] = rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/azurecost/front/dashboard.php';

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public static function kinds(): array
    {
        return [
            'budget_over' => __('Budget exceeded', 'azurecost'),
            'budget_risk' => __('Budget at risk', 'azurecost'),
            'commitment_depleted' => __('Commitment depleted', 'azurecost'),
            'commitment_risk' => __('Commitment at risk', 'azurecost'),
            'collection_problem' => __('Collection problem', 'azurecost'),
        ];
    }

    public function getTags()
    {
        $tags = [
            'azurecost.title' => __('Title', 'azurecost'),
            'azurecost.message' => __('Message', 'azurecost'),
            'azurecost.kind' => __('Kind of alert', 'azurecost'),
            'azurecost.date' => __('Date', 'azurecost'),
            'azurecost.organization' => __('Organisation (subtitle)', 'azurecost'),
            'azurecost.url' => __('Address of the panel', 'azurecost'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }
}
