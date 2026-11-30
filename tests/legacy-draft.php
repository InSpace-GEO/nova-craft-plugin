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
$layoutChanged = false;
$tabs = $layout->getTabs();
$tab = $tabs[0] ?? new craft\models\FieldLayoutTab(['name'=>'Content']);
if (!$layout->getFieldByHandle($field->handle)) {
    $tab->elements = [...$tab->elements,new craft\fieldlayoutelements\CustomField($field)];
    $layout->setTabs($tabs ?: [$tab]);
    $type->setFieldLayout($layout);
    if (!$nova->sections()->saveEntryType($type)) throw new LogicException(json_encode($type->getErrors()));
    $layoutChanged = true;
}
$hasRedactor = Craft::$app->getPlugins()->isPluginEnabled('redactor');
if ($hasRedactor && !$type->getFieldLayout()->getFieldByHandle('legacyArticle')) {
    $article = $fields->getFieldByHandle('legacyArticle') ?? new \craft\redactor\Field([
        'name'=>'Article','handle'=>'legacyArticle','groupId'=>$field->groupId,
    ]);
    if (!$article->id && !$fields->saveField($article)) throw new LogicException(json_encode($article->getErrors()));
    $tab->elements = [...$tab->elements,new craft\fieldlayoutelements\CustomField($article)];
    $layout->setTabs($tabs ?: [$tab]);
    $type->setFieldLayout($layout);
    if (!$nova->sections()->saveEntryType($type)) throw new LogicException(json_encode($type->getErrors()));
    $layoutChanged = true;
}
// Start a fresh CMS request after creating fields so Craft 3 reloads the persisted layout.
if ($layoutChanged) {
    if (in_array('--verify', $argv, true)) throw new LogicException('The fixture layout was not retained.');
    $child = proc_open([PHP_BINARY,__FILE__,'--verify'],[STDIN,STDOUT,STDERR],$pipes);
    if (!is_resource($child)) throw new LogicException('Could not start the fixture verification.');
    exit(proc_close($child));
}
$entry=craft\elements\Entry::find()->section('legacyPilot')->slug('example')->one();
if (!$entry) {
  $entry=new craft\elements\Entry(['siteId'=>$site->id,'sectionId'=>$section->id,'typeId'=>$section->getEntryTypes()[0]->id,'authorId'=>$user->id,'title'=>'Pilot example','slug'=>'example']);
  if (!Craft::$app->elements->saveElement($entry)) throw new LogicException(json_encode($entry->getErrors()));
}
if ($hasRedactor) $entry->setFieldValue('legacyArticle','<h2>Original heading</h2><p>Original body.</p>');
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

// Exercise the live-example fallback without a captured copy of the fields.
$liveExample = $plan;
unset($liveExample['example']);
$d['url'] .= '-copy';
$copyId = $write($d,$liveExample);
$copy = craft\elements\Entry::find()->id($copyId)->drafts()->status(null)->one();
if (!$copy || !$copy->getIsUnpublishedDraft() || $copy->getFieldValue('legacySummary') !== 'Edited summary') {
    throw new LogicException('Native example duplication did not produce an independent draft.');
}
$d['publication_status'] = 'publish';
$d['version_number']++;
$d['content_item_version_id'] = '103';
$d['id'] = '00000000-0000-4000-8000-000000000003';
$publish = static fn()=>InSpace\NovaCraft\DraftWriter::create($dir,$d,$liveExample,(string)$user->id,true,true);
if ($publish() !== $copyId || $publish() !== $copyId) throw new LogicException('Publication created another target.');
$public = craft\elements\Entry::find()->id($copyId)->siteId($site->id)->one();
if (!$public || $public->getIsDraft() || $public->getStatus() !== 'live' || $public->getUrl() !== $d['url']) {
    throw new LogicException('Draft promotion did not produce the requested live entry.');
}
$d['url'] .= '-direct';
$directId = InSpace\NovaCraft\DraftWriter::create($dir,$d,$plan,(string)$user->id,true,true);
$direct = craft\elements\Entry::find()->id($directId)->siteId($site->id)->one();
if (!$direct || $direct->getIsDraft() || $direct->getUrl() !== $d['url']) throw new LogicException('Direct publication failed.');
echo "Native duplication, draft promotion, direct publishing and replay passed\n";

if ($hasRedactor) {
    $bodyPlan = $plan;
    $bodyPlan['article_fields'] = ['legacyArticle'];
    $bodyPlan['values']['legacyArticle'] = '<h2>New heading</h2><p>Body with <strong>emphasis</strong>.</p>';
    $d['publication_status'] = 'draft';
    $d['url'] .= '-article';
    $id = $write($d,$bodyPlan);
    $article = craft\elements\Entry::find()->id($id)->drafts()->status(null)->one();
    if ($article->getFieldValue('legacyArticle')->getRawContent() !== $bodyPlan['values']['legacyArticle']) {
        throw new LogicException('The delivered Redactor markup changed.');
    }
    echo "Redactor formatted article passed\n";
}

// Craft 3 and 4 store Matrix children as blocks rather than nested entries.
$matrixSection = $nova->sections()->getSectionByHandle('legacyMatrix');
if (!$matrixSection) {
    $matrixSection = new craft\models\Section(['name'=>'Matrix articles','handle'=>'legacyMatrix','type'=>'channel',
        'siteSettings'=>[new craft\models\Section_SiteSettings(['siteId'=>$site->id,'hasUrls'=>true,
            'enabledByDefault'=>true,'uriFormat'=>'matrix/{slug}','template'=>'pilot/entry'])]]);
    if (!$nova->sections()->saveSection($matrixSection)) throw new LogicException(json_encode($matrixSection->getErrors()));
}
$matrixType = $matrixSection->getEntryTypes()[0];
$matrix = $fields->getFieldByHandle('legacyBlocks');
if (!$matrix) {
    $matrix = new craft\fields\Matrix(['groupId'=>$field->groupId,'name'=>'Blocks','handle'=>'legacyBlocks']);
    $matrix->setBlockTypes(['new1'=>['name'=>'Paragraph','handle'=>'paragraph',
        'fields'=>['new1'=>['name'=>'Copy','handle'=>'copy','type'=>craft\fields\PlainText::class]]]]);
    if (!$fields->saveField($matrix)) throw new LogicException(json_encode($matrix->getErrors()));
}
if (!$matrixType->getFieldLayout()->getFieldByHandle('legacyBlocks')) {
    $layout = $matrixType->getFieldLayout();
    $tab = new craft\models\FieldLayoutTab(['name'=>'Blocks']);
    $tab->setLayout($layout);
    $tab->elements = [new craft\fieldlayoutelements\CustomField($matrix)];
    $layout->setTabs([...$layout->getTabs(),$tab]);
    $matrixType->setFieldLayout($layout);
    if (!$nova->sections()->saveEntryType($matrixType)) throw new LogicException(json_encode($matrixType->getErrors()));
}
$source = craft\elements\Entry::find()->section('legacyMatrix')->slug('matrix-example')->one();
if (!$source) {
    $source = new craft\elements\Entry(['siteId'=>$site->id,'sectionId'=>$matrixSection->id,'typeId'=>$matrixType->id,
        'authorId'=>$user->id,'title'=>'Matrix example','slug'=>'matrix-example']);
    $source->setFieldValue('legacyBlocks',['new1'=>['type'=>'paragraph','enabled'=>true,'fields'=>['copy'=>'Existing block']]]);
    if (!Craft::$app->elements->saveElement($source)) throw new LogicException(json_encode($source->getErrors()));
}
if (InSpace\NovaCraft\DraftWriter::captureExample($source) !== null) throw new LogicException('Legacy Matrix requires native duplication.');
$d['url'] = rtrim($site->baseUrl,'/').'/matrix/'.$slug;
$d['publication_status']='draft';
$matrixPlan=['scope'=>[$site->id,$matrixSection->id,$matrixType->id,$source->id],
    'values'=>['title'=>'Independent Matrix draft'],'omit_on_create'=>[]];
$matrixId = $write($d,$matrixPlan);
$matrixDraft = craft\elements\Entry::find()->id($matrixId)->drafts()->status(null)->one();
$originalBlock = $source->getFieldValue('legacyBlocks')->one();
$draftBlock = $matrixDraft?->getFieldValue('legacyBlocks')->one();
if (!$draftBlock || !$originalBlock || $draftBlock->ownerId != $matrixId || $originalBlock->ownerId != $source->id ||
    $originalBlock->id === $draftBlock->id || $draftBlock->getFieldValue('copy') !== 'Existing block') {
    throw new LogicException('The draft must own an independent copy of the original Matrix block.');
}
echo "Legacy Matrix block ownership and content preservation passed\n";

$draftBlock->setFieldValue('copy','Edited draft block');
if (!Craft::$app->getElements()->saveElement($draftBlock)) throw new LogicException('Could not edit the draft block.');
$d['version_number']++;
$d['content_item_version_id']='104';
$d['id']='00000000-0000-4000-8000-000000000004';
$d['publication_status']='publish';
$matrixPlan['values']['title']='Published Matrix article';
foreach ([1,2] as $pass) {
    $id = InSpace\NovaCraft\DraftWriter::create($dir,$d,$matrixPlan,(string)$user->id,true,true);
    if ($id !== $matrixId) throw new LogicException('Matrix publication changed the native ID.');
}
$published = craft\elements\Entry::find()->id($matrixId)->one();
$original = craft\elements\Entry::find()->id($source->id)->one();
if (!$published || $published->getFieldValue('legacyBlocks')->one()?->getFieldValue('copy') !== 'Edited draft block'
    || $original->getFieldValue('legacyBlocks')->one()?->getFieldValue('copy') !== 'Existing block') {
    throw new LogicException('Publishing changed the example or dropped the draft block edit.');
}
echo "Independent Matrix edit, publication and replay passed\n";
