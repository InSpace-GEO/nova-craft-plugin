<?php
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\models\{EntryType, FieldLayoutTab, Section, Section_SiteSettings};
use InSpace\NovaCraft\controllers\DraftController;
use InSpace\NovaCraft\DraftWriter;

$storage = sys_get_temp_dir().'/nova-discovery-'.bin2hex(random_bytes(6));
putenv('CRAFT_STORAGE_PATH='.$storage);
$_SERVER = ['SCRIPT_NAME'=>'/index.php','REQUEST_URI'=>'/admin/nova','HTTP_HOST'=>'localhost:18751',
    'SERVER_NAME'=>'localhost','REQUEST_METHOD'=>'POST'] + $_SERVER;
$_SERVER['SCRIPT_FILENAME'] = '/app/web/index.php';
require '/app/bootstrap.php';
$app = require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/web.php';
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,$e.PHP_EOL); exit(1); });
$site = $app->getSites()->getSiteByHandle('novaDutchPreview');
if ($site?->getBaseUrl() !== 'http://localhost:18751/nl/') { throw new RuntimeException('Requires the local Dutch fixture.'); }
$entries = $app->getEntries();
$fields = $app->getFields();
$actor = $app->getUsers()->getUserByUsernameOrEmail('editor');
$app->getUser()->setIdentity($actor);
$controller = new DraftController('draft', $app->getPlugins()->getPlugin('nova'));
$options = [['label'=>'Blog','value'=>'blog'],['label'=>'News','value'=>'news']];
foreach ([false,true] as $nativeDuplicate) {
    $handle = $nativeDuplicate ? 'mixedRichNative' : 'mixedRichCaptured';
    $specs = ['article'=>[\craft\ckeditor\Field::class,[]], 'classification'=>[\craft\fields\Checkboxes::class,['options'=>$options]]];
    if ($nativeDuplicate) { $specs['colour'] = [\craft\fields\Color::class,['allowCustomColors'=>true]]; }
    $elements = [new \craft\fieldlayoutelements\TitleField()];
    foreach ($specs as $suffix=>[$class,$settings]) {
        $key = $handle.ucfirst($suffix);
        $field = $fields->getFieldByHandle($key);
        if (!$field) {
            $field = new $class(['name'=>ucfirst($suffix),'handle'=>$key]+$settings);
            if (!$fields->saveField($field)) { throw new RuntimeException(json_encode($field->getErrors())); }
        }
        $elements[] = new CustomField($field);
    }
    $type = $entries->getEntryTypeByHandle($handle);
    if (!$type) {
        $type = new EntryType(['name'=>$handle,'handle'=>$handle]);
        $layout = $type->getFieldLayout();
        $tab = new FieldLayoutTab(['name'=>'Article']);
        $tab->setLayout($layout);
        $tab->setElements($elements);
        $layout->setTabs([$tab]);
        $type->setFieldLayout($layout);
        if (!$entries->saveEntryType($type)) { throw new RuntimeException(json_encode($type->getErrors())); }
    }
    $section = $entries->getSectionByHandle($handle);
    if (!$section) {
        $section = new Section(['name'=>$handle,'handle'=>$handle,'type'=>Section::TYPE_CHANNEL,'propagationMethod'=>\craft\enums\PropagationMethod::None]);
        $section->setEntryTypes([$type]);
        $section->setSiteSettings([new Section_SiteSettings(['siteId'=>$site->id,'hasUrls'=>true,'uriFormat'=>strtolower($handle).'/{slug}','template'=>'nova-demo/mixed-article'])]);
        if (!$entries->saveSection($section)) { throw new RuntimeException(json_encode($section->getErrors())); }
    } elseif ($section->getSiteSettings()[$site->id]->template !== 'nova-demo/mixed-article') {
        $section->getSiteSettings()[$site->id]->template = 'nova-demo/mixed-article';
        if (!$entries->saveSection($section)) { throw new RuntimeException(json_encode($section->getErrors())); }
    }
    $body = $handle.'Article';
    $labels = $handle.'Classification';
    $example = Entry::find()->siteId($site->id)->sectionId($section->id)->slug('design')->one();
    if (!$example) {
        $example = new Entry(['title'=>'Mixed design','slug'=>'design','siteId'=>$site->id,'typeId'=>$type->id,'sectionId'=>$section->id,'authorIds'=>[$actor->id]]);
        $example->setFieldValues([$body=>'<h2>Lokale dienstverlening</h2><p>Optional paragraph</p>',$labels=>['blog']]);
        if ($nativeDuplicate) { $example->setFieldValue($handle.'Colour','#123456'); }
        if (!$app->getElements()->saveElement($example)) { throw new RuntimeException(json_encode($example->getErrors())); }
    }
    $heading = "rich:{$body}:h2:1";
    $paragraph = "rich:{$body}:p:1";
    $params = ['entryId'=>$example->id,'siteId'=>$site->id,'field'=>$heading,'contentType'=>'informative'];
    $call = function(array $request) use ($app,$controller,$params) {
        $app->getRequest()->setBodyParams($request+$params);
        $response = $controller->actionRule();
        if ($response->getStatusCode() !== 200) { throw new RuntimeException(json_encode($response->data)); }
        return $response->data;
    };
    $layout = $call(['operation'=>'read']);
    if (($layout['previewValues'][$heading] ?? null) !== 'Lokale dienstverlening') { throw new RuntimeException('Missing heading'); }
    $changes = [$heading=>['purpose'=>'custom','label'=>'Section heading','instructions'=>'Introduce the section'],$paragraph=>['purpose'=>'omit','instructions'=>'']];
    $call(['operation'=>'saveLayout','revision'=>(string)$layout['revision'],'layoutOwner'=>$layout['layoutOwner'],'changes'=>json_encode($changes)]);
    $reloaded = $call(['operation'=>'read']);
    if ($reloaded['revision'] !== $layout['revision']+1) { throw new RuntimeException('Mapping was not saved'); }
    $capture = DraftWriter::captureExample($example);
    if (($capture === null) !== $nativeDuplicate) { throw new RuntimeException('Unexpected design capture mode'); }
    $plan = ['scope'=>[$site->id,$section->id,$type->id,$example->id],'values'=>[$heading=>'Mapped heading'],'omit_on_create'=>[$paragraph],
        'example'=>$capture ?? ['nativeDuplicate'=>true,'fields'=>DraftWriter::captureRichFields($example)]];
    $slug = 'test-'.bin2hex(random_bytes(5));
    $delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002','client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),'language'=>$site->language,'url'=>$site->getBaseUrl().strtolower($handle).'/'.$slug,'publication_status'=>'draft'];
    $id = DraftWriter::create($storage.'/'.$handle,$delivery,$plan,(string)$actor->id);
    $draft = Entry::find()->drafts()->id($id)->siteId($site->id)->status(null)->one();
    $html = $draft->getFieldValue($body)->getRawContent();
    if (!str_contains($html,'Mapped heading') || str_contains($html,'Optional paragraph') || $fields->getFieldByHandle($labels)->serializeValue($draft->getFieldValue($labels),$draft) !== ['blog']) {
        throw new RuntimeException('Incorrect native draft');
    }
    if ($nativeDuplicate && (string)$draft->getFieldValue($handle.'Colour') !== (string)$example->getFieldValue($handle.'Colour')) { throw new RuntimeException('Unrelated field changed'); }
    $draft->setFieldValue($labels,['news']);
    if (!$app->getElements()->saveElement($draft)) { throw new RuntimeException('Could not save editorial edit'); }
    $delivery['version_number'] = 2;
    $delivery['id'] = '00000000-0000-4000-8000-000000000003';
    $delivery['content_item_version_id'] = '102';
    $delivery['source_sha256'] = str_repeat('f',64);
    $plan['values'][$heading] = 'Updated heading';
    foreach (['update','replay'] as $operation) {
        if (DraftWriter::create($storage.'/'.$handle,$delivery,$plan,(string)$actor->id) !== $id) { throw new RuntimeException("Duplicate on $operation"); }
    }
    $draft = Entry::find()->drafts()->id($id)->siteId($site->id)->status(null)->one();
    if (!str_contains($draft->getFieldValue($body)->getRawContent(),'Updated heading')
        || $fields->getFieldByHandle($labels)->serializeValue($draft->getFieldValue($labels),$draft) !== ['news']) {
        throw new RuntimeException('Update lost mapped or independent editorial changes');
    }
    echo "$handle discovered, mapped, reloaded, written, updated and replayed on draft $id\n";
}
