<?php

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayoutTab;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$fields = Craft::$app->getFields();
$entries = Craft::$app->getEntries();
$type = $entries->getEntryTypeByHandle('novaService') ?? new EntryType(['name' => 'Service', 'handle' => 'novaService']);
$layout = $type->getFieldLayout();
$tabs = $layout->getTabs();
$tab = $tabs[0] ?? new FieldLayoutTab(['name' => 'Content']);
$tab->setLayout($layout);
$elements = $tab->getElements();
foreach (['serviceCopy' => 'Service description', 'editorNote' => 'Editor note', 'seoTitle' => 'SEO title', 'metaDescription' => 'Meta description'] as $handle => $name) {
    if ($layout->getFieldByHandle($handle)) { continue; }
    $field = $fields->getFieldByHandle($handle) ?? new PlainText(['handle' => $handle, 'name' => $name]);
    if (!$field->id && !$fields->saveField($field)) {
        throw new RuntimeException(json_encode($field->getErrors()));
    }
    $elements[] = new CustomField($field);
}
$tab->setElements($elements);
$layout->setTabs($tabs ?: [$tab]);
if (!$entries->saveEntryType($type)) {
    throw new RuntimeException(json_encode($type->getErrors()));
}
