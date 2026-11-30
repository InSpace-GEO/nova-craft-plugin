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
$entry=craft\elements\Entry::find()->section('legacyPilot')->slug('example')->one();
if (!$entry) {
  $entry=new craft\elements\Entry(['siteId'=>$site->id,'sectionId'=>$section->id,'typeId'=>$section->getEntryTypes()[0]->id,'authorId'=>$user->id,'title'=>'Pilot example','slug'=>'example']);
  if (!Craft::$app->elements->saveElement($entry)) throw new LogicException(json_encode($entry->getErrors()));
}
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
$plan=['scope'=>[$site->id,$entry->sectionId,$entry->typeId,$entry->id],'values'=>['title'=>'Pilot draft'],'omit_on_create'=>[],'example'=>$design];
$dir=sys_get_temp_dir().'/nova-'.$slug;
$write=static fn($delivery,$layout)=>InSpace\NovaCraft\DraftWriter::create($dir,$delivery,$layout,(string)$user->id);
$id=$write($d,$plan);
$draft=craft\elements\Entry::find()->id($id)->drafts()->status(null)->one();
if (!$draft || !$draft->getIsUnpublishedDraft() || $draft->title!=='Pilot draft' || $draft->uri!=='pilot/'.$slug || $write($d,$plan)!==$id) throw new LogicException('Draft or replay check failed');
echo "Draft and replay passed\n";
$d['version_number']=2;
$d['id']='00000000-0000-4000-8000-000000000002';
$d['content_item_version_id']='102';
$d['source_sha256']=str_repeat('f',64);
$plan['values']['title']='Edited pilot draft';
if ($write($d,$plan)!==$id || $write($d,$plan)!==$id) throw new LogicException('Unexpected update target');
$draft=craft\elements\Entry::find()->id($id)->drafts()->status(null)->one();
if (!$draft->getIsUnpublishedDraft() || $draft->title!=='Edited pilot draft' || craft\elements\Entry::find()->siteId($site->id)->uri($draft->uri)->drafts(null)->status(null)->count()!=1 || craft\elements\Entry::find()->id($entry->id)->one()->title!=='Pilot example') throw new LogicException('Unexpected draft or source state');
echo "Native update, replay and source preservation passed\n";
