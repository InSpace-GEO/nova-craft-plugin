<?php
if (getenv('NOVA_DISPOSABLE_LEGACY_FIXTURE') !== '1') { throw new LogicException('Use an isolated local legacy fixture.'); }
define('CRAFT_BASE_PATH','/app');
define('CRAFT_VENDOR_PATH','/app/vendor');
require CRAFT_VENDOR_PATH.'/autoload.php';
if (class_exists(Dotenv\Dotenv::class)) {
  $dotenv = method_exists(Dotenv\Dotenv::class,'createUnsafeImmutable') ? Dotenv\Dotenv::createUnsafeImmutable('/app') : Dotenv\Dotenv::create('/app');
  $dotenv->load();
}
require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
$nova=Craft::$app->plugins->getPlugin('nova');
if (!$nova || !$nova->hasCpSection) throw new LogicException('Missing NOVA plugin');
$site=Craft::$app->sites->primarySite;
if (rtrim($site->getBaseUrl(),'/') !== 'http://localhost:18751') throw new LogicException('Unexpected legacy fixture URL.');
$user=Craft::$app->users->getUserByUsernameOrEmail('editor');
Craft::$app->user->setIdentity($user);
$sections=$nova->sections()->getAllSections();
$count=$nova->exampleQuery($site->id)->count();
if (!class_exists(InSpace\NovaCraft\controllers\ReadyController::class)) throw new LogicException('Missing webhook controller');
echo "Boot and editable example query passed on ".Craft::$app->version." ($count example entries)\n";
$section=$nova->sections()->getSectionByHandle('legacyPilot');
if (!$section) {
  $section=new craft\models\Section(['name'=>'Pilot articles','handle'=>'legacyPilot','type'=>'channel',
    'siteSettings'=>[new craft\models\Section_SiteSettings(['siteId'=>$site->id,'enabledByDefault'=>true,'hasUrls'=>true,'uriFormat'=>'pilot/{slug}','template'=>'pilot/entry'])]]);
  if (!$nova->sections()->saveSection($section)) throw new LogicException(json_encode($section->getErrors()));
}
$fields = Craft::$app->getFields();
$field = $fields->getFieldByHandle('legacySummary');
if (!$field) {
    $group = $fields->getAllGroups()[0] ?? new craft\models\FieldGroup(['name'=>'Articles']);
    if (!$group->id && !$fields->saveGroup($group)) throw new LogicException('Unable to create the fixture group.');
    $field = new craft\fields\PlainText(['groupId'=>$group->id,'name'=>'Summary','handle'=>'legacySummary']);
    if (!$fields->saveField($field)) throw new LogicException(json_encode($field->getErrors()));
}
$type = $section->getEntryTypes()[0];
$layout = $type->getFieldLayout();
if (!$layout->getFieldByHandle($field->handle)) {
    $tabs = $layout->getTabs();
    $tab = $tabs[0] ?? new craft\models\FieldLayoutTab(['name'=>'Content']);
    $tab->elements = [...$tab->elements,new craft\fieldlayoutelements\CustomField($field)];
    $layout->setTabs($tabs ?: [$tab]);
    $type->setFieldLayout($layout);
    if (!$nova->sections()->saveEntryType($type)) throw new LogicException(json_encode($type->getErrors()));
}
$entry=craft\elements\Entry::find()->section('legacyPilot')->slug('example')->one();
if (!$entry) {
  $entry=new craft\elements\Entry(['siteId'=>$site->id,'sectionId'=>$section->id,'typeId'=>$section->getEntryTypes()[0]->id,'authorId'=>$user->id,'title'=>'Pilot example','slug'=>'example']);
  if (!Craft::$app->elements->saveElement($entry)) throw new LogicException(json_encode($entry->getErrors()));
}
$entry->setFieldValue('legacySummary','Original summary');
if (!Craft::$app->elements->saveElement($entry)) throw new LogicException(json_encode($entry->getErrors()));
$match=$nova->exampleQuery($site->id)->sectionId($section->id)->id($entry->id)->one();
if (!$match || $nova->exampleOption($match)['id'] !== (string)$entry->id) throw new LogicException('Example not selectable');
echo "Selectable example found\n";
$route=InSpace\NovaCraft\TemplateSync::sectionRoute($entry);
if (($route['path_prefix']??null)!=='/pilot/') throw new LogicException('Route missing');
$design=InSpace\NovaCraft\DraftWriter::captureExample($entry);
InSpace\NovaCraft\DraftWriter::checkSyncDesign($entry,$design);
echo "Design capture and route passed\n";
$slug='test-'.bin2hex(random_bytes(6));
$d=['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002','client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),'language'=>$site->language,'url'=>rtrim($site->baseUrl,'/').'/pilot/'.$slug,'publication_status'=>'draft'];
$plan=['scope'=>[$site->id,$entry->sectionId,$entry->typeId,$entry->id],'values'=>['title'=>'Pilot draft','legacySummary'=>'Draft summary'],'instances'=>['legacySummary'=>InSpace\NovaCraft\NativeField::instanceId($entry,$field)],'omit_on_create'=>[],'example'=>$design];
$dir=sys_get_temp_dir().'/nova-'.$slug;
$write=static fn($delivery,$layout)=>InSpace\NovaCraft\DraftWriter::create($dir,$delivery,$layout,(string)$user->id);
$id=$write($d,$plan);
$draft=craft\elements\Entry::find()->id($id)->drafts()->status(null)->one();
if (!$draft || !$draft->getIsUnpublishedDraft() || $draft->getFieldValue('legacySummary')!=='Draft summary' || $draft->title!=='Pilot draft' || $draft->uri!=='pilot/'.$slug || $write($d,$plan)!==$id) throw new LogicException('Draft or replay check failed');
echo "Draft and replay passed\n";
$d['version_number']=2;
$d['id']='00000000-0000-4000-8000-000000000002';
$d['content_item_version_id']='102';
$d['source_sha256']=str_repeat('f',64);
$plan['values']['title']='Edited pilot draft';
$plan['values']['legacySummary']='Edited summary';
if ($write($d,$plan)!==$id || $write($d,$plan)!==$id) throw new LogicException('Unexpected update target');
$draft=craft\elements\Entry::find()->id($id)->drafts()->status(null)->one();
if (!$draft->getIsUnpublishedDraft() || $draft->getFieldValue('legacySummary')!=='Edited summary' || $draft->title!=='Edited pilot draft' || craft\elements\Entry::find()->siteId($site->id)->uri($draft->uri)->drafts(null)->status(null)->count()!=1 || craft\elements\Entry::find()->id($entry->id)->one()->title!=='Pilot example') throw new LogicException('Unexpected draft or source state');
echo "Native update, replay and source preservation passed\n";

$omitted = $plan;
unset($omitted['values']['legacySummary']);
$omitted['omit_on_create'] = ['legacySummary'];
$d['url'] .= '-omitted';
$omittedId = $write($d,$omitted);
$omittedEntry = craft\elements\Entry::find()->id($omittedId)->drafts()->status(null)->one();
if (!$omittedEntry || (string)$omittedEntry->getFieldValue('legacySummary') !== ''
    || craft\elements\Entry::find()->id($entry->id)->one()->getFieldValue('legacySummary') !== 'Original summary') {
    throw new LogicException('Field omission changed unrelated source content.');
}
Craft::$app->setEdition(Craft::Pro);
$restricted = new craft\elements\User(['username'=>'restricted','admin'=>false]);
if (InSpace\NovaCraft\DraftWriter::canSaveDraft($entry,$restricted)) {
    throw new LogicException('The entry was editable without permission.');
}
echo "Optional field omission and restricted entry access passed\n";
$view = Craft::$app->getView();
$view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);
$view->getTwig()->load('nova/index');
echo "Mapping template compiled\n";
