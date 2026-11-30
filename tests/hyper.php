<?php
use craft\elements\Entry;
use craft\fieldlayoutelements\{CustomField,TitleField};
use craft\models\{EntryType,FieldLayoutTab,Section,Section_SiteSettings};
use InSpace\NovaCraft\DraftWriter;
use verbb\hyper\fields\HyperField;

require '/app/bootstrap.php';
$app = require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,(string)$e.PHP_EOL); exit(1); });
$site = $app->getSites()->getPrimarySite();
if (rtrim($site->getBaseUrl(),'/') !== 'http://localhost:18751' || !$app->getPlugins()->isPluginEnabled('hyper')) {
    throw new RuntimeException('Requires the local preview with Hyper installed.');
}
$actor = $app->getUsers()->getUserByUsernameOrEmail('editor');
$fields = $app->getFields();
$field = $fields->getFieldByHandle('demoHyperCta') ?? new HyperField(['name'=>'CTA','handle'=>'demoHyperCta']);
if (!$field->getLinkTypeByHandle($field->defaultLinkType)) {
    $field->setLinkTypes([['type'=>\verbb\hyper\links\Url::class,'handle'=>$field->defaultLinkType,'label'=>'URL','enabled'=>true]]);
    if (!$fields->saveField($field)) { throw new RuntimeException(json_encode($field->getErrors())); }
}
$entries = $app->getEntries();
$type = $entries->getEntryTypeByHandle('demoHyperArticle');
if (!$type) {
    $type = new EntryType(['name'=>'Linked article','handle'=>'demoHyperArticle']);
    $layout = $type->getFieldLayout();
    $tab = new FieldLayoutTab(['name'=>'Article']);
    $tab->setLayout($layout);
    $tab->setElements([new TitleField(),new CustomField($field)]);
    $layout->setTabs([$tab]);
    $type->setFieldLayout($layout);
    if (!$entries->saveEntryType($type)) { throw new RuntimeException(json_encode($type->getErrors())); }
}
$section = $entries->getSectionByHandle('demoHyper');
if (!$section) {
    $section = new Section(['name'=>'Linked articles','handle'=>'demoHyper','type'=>Section::TYPE_CHANNEL]);
    $section->setEntryTypes([$type]);
    $section->setSiteSettings([new Section_SiteSettings(['siteId'=>$site->id,'hasUrls'=>true,'uriFormat'=>'linked/{slug}','template'=>'index'])]);
    if (!$entries->saveSection($section)) { throw new RuntimeException(json_encode($section->getErrors())); }
}
$example = Entry::find()->sectionId($section->id)->slug('example')->one();
if (!$example) {
    $example = new Entry(['siteId'=>$site->id,'typeId'=>$type->id,'sectionId'=>$section->id,'title'=>'Example','slug'=>'example','authorIds'=>[$actor->id]]);
}
if (!$example->getFieldValue($field->handle)->first()) {
    $example->setFieldValue($field->handle,[['handle'=>$field->defaultLinkType,'linkValue'=>'https://example.test/old','linkText'=>'Old label','newWindow'=>true]]);
    if (!$app->getElements()->saveElement($example)) { throw new RuntimeException(json_encode($example->getErrors())); }
}
$slug = 'pilot-'.bin2hex(random_bytes(5));
$dir = sys_get_temp_dir().'/hyper-'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002','client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),'language'=>$site->language,'url'=>'http://localhost:18751/linked/'.$slug,'publication_status'=>'draft'];
$plan = ['scope'=>[$site->id,$section->id,$type->id,$example->id],'values'=>[$field->handle=>'https://example.test/new','label:'.$field->handle=>'New label'],'url_fields'=>[$field->handle],'omit_on_create'=>[]];
$id = DraftWriter::create($dir,$delivery,$plan,(string)$actor->id);
$draft = Entry::find()->drafts()->id($id)->status(null)->one();
$link = $draft->getFieldValue($field->handle)->first();
if (!$draft->getIsUnpublishedDraft() || $link->linkValue !== 'https://example.test/new' || $link->linkText !== 'New label' || !$link->newWindow) { throw new RuntimeException('Hyper create mismatch'); }
$delivery['id'] = '00000000-0000-4000-8000-000000000003';
$delivery['content_item_version_id'] = '102';
$delivery['source_sha256'] = str_repeat('f',64);
$delivery['version_number'] = 2;
unset($plan['values']['label:'.$field->handle]);
$plan['values'][$field->handle] = 'https://example.test/updated';
foreach (['update','replay'] as $operation) {
    if (DraftWriter::create($dir,$delivery,$plan,(string)$actor->id) !== $id) { throw new RuntimeException('Unexpected duplicate'); }
}
$link = Entry::find()->drafts()->id($id)->status(null)->one()->getFieldValue($field->handle)->first();
if ($link->linkText !== 'New label' || $link->linkValue !== 'https://example.test/updated' || !$link->newWindow) { throw new RuntimeException('Hyper update mismatch'); }
echo "Native Hyper destination, label, independent settings, update and replay passed.\n";
