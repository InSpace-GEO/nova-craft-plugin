<?php

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayoutTab;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$fields = Craft::$app->getFields();
$entries = Craft::$app->getEntries();
if ($entries->getEntryTypeByHandle('novaService')) {
    return;
}
$type = new EntryType(['name' => 'Service', 'handle' => 'novaService']);
$layout = $type->getFieldLayout();
$tab = new FieldLayoutTab(['name' => 'Content']);
$tab->setLayout($layout);
$elements = [];
foreach (['serviceCopy' => 'Service description', 'editorNote' => 'Editor note'] as $handle => $name) {
    $field = $fields->getFieldByHandle($handle) ?? new PlainText(['handle' => $handle, 'name' => $name]);
    if (!$field->id && !$fields->saveField($field)) {
        throw new RuntimeException(json_encode($field->getErrors()));
    }
    $elements[] = new CustomField($field);
}
$tab->setElements($elements);
$layout->setTabs([$tab]);
if (!$entries->saveEntryType($type)) {
    throw new RuntimeException(json_encode($type->getErrors()));
}
