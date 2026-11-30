<?php

namespace InSpace\NovaCraft;

use craft\base\Plugin as CraftPlugin;

final class Plugin extends CraftPlugin
{
    public function init(): void
    {
        $this->hasCpSection = true;
        parent::init();
    }

    public static function sections()
    {
        return version_compare(\Craft::$app->getVersion(), '5.0', '<')
            ? \Craft::$app->getSections()
            : \Craft::$app->getEntries();
    }

    public static function layoutFields(\craft\models\FieldLayout $layout): array
    {
        return method_exists($layout, 'getCustomFields') ? $layout->getCustomFields() : $layout->getFields();
    }

    public function exampleQuery(int $siteId): \craft\elements\db\EntryQuery
    {
        if (!in_array($siteId,\Craft::$app->getSites()->getEditableSiteIds(),true)) {
            throw new \yii\web\ForbiddenHttpException();
        }
        $query = \craft\elements\Entry::find()->siteId($siteId)->editable();
        if (method_exists($query, 'savable')) {
            $query->savable();
        }
        return $query->status(null)
            ->drafts(null)->provisionalDrafts(false)->savedDraftsOnly();
    }

    public function exampleOption(\craft\elements\Entry $entry): array
    {
        $title = $entry->title ?: ($entry->uri ?: 'Entry '.$entry->id);
        $url = $entry->getUrl();
        if ($entry->getIsDraft() || $entry->getStatus() !== 'live') {
            $title .= ' · '.($entry->getIsDraft() ? ($entry->draftName ?: 'Draft') : $entry->getStatus());
            if ($url) {
                $url = \craft\helpers\UrlHelper::cpUrl('nova',['action'=>'nova/draft/example-preview','entryId'=>$entry->id,'siteId'=>$entry->siteId]);
            }
        }
        return ['id'=>(string)$entry->id,'title'=>$title,'url'=>$url,'uri'=>$entry->uri];
    }

    public function exampleOptions(array $entries, bool $showPaths = false): array
    {
        $options = array_map([$this,'exampleOption'],$entries);
        $titles = array_count_values(array_column($options,'title'));
        foreach ($options as &$option) {
            $option['label'] = $option['title'];
            if (($showPaths || $titles[$option['title']] > 1) && $option['uri']) {
                $option['label'] .= ' · /'.($option['uri'] === '__home__' ? '' : $option['uri']);
            }
        }
        unset($option);
        $labels = array_count_values(array_column($options,'label'));
        foreach ($options as &$option) {
            if ($labels[$option['label']] > 1) { $option['label'] .= ' · #'.$option['id']; }
        }
        return $options;
    }
}
