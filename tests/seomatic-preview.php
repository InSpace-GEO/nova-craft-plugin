<?php
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\UrlHelper;
use InSpace\NovaCraft\DraftWriter;
use nystudio107\seomatic\fields\SeoSettings;
use nystudio107\seomatic\Seomatic;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function (Throwable $error) { fwrite(STDERR,$error->getMessage().PHP_EOL); exit(1); });
$site = Craft::$app->getSites()->getPrimarySite();
if (rtrim($site->getBaseUrl(),'/') !== 'http://localhost:18751' || !Craft::$app->getPlugins()->isPluginEnabled('seomatic')) {
    throw new RuntimeException('Requires the local Craft preview with SEOmatic enabled.');
}
$article = in_array('--article',$argv,true);
$section = $article ? 'inmeetadvies' : 'atelierprojecten';
$titleField = $article ? 'browserCopy' : 'seoTitle';
$descriptionField = $article ? 'searchSnippet' : 'metaDescription';
$source = Entry::find()->section($section)->slug($article ? 'twee-ramen' : 'leeshoek')->one();
$user = Craft::$app->getUsers()->getUserByUsernameOrEmail('editor');
$bundles = Seomatic::$plugin->metaBundles;
$bundle = $bundles->getContentMetaBundleForElement($source);
$previousTitle = $bundle->metaGlobalVars->seoTitle;
$previousDescription = $bundle->metaGlobalVars->seoDescription;
if (!$article) {
    // Configure the local section as a site integrator would in Content SEO.
    $bundle->metaGlobalVars->seoTitle = '{{ entry.seoTitle }}';
    $bundle->metaGlobalVars->seoDescription = '{{ entry.metaDescription }}';
    $bundles->updateMetaBundle($bundle,$site->id);
}
$slug = 'nova-seomatic-'.bin2hex(random_bytes(6));
$dir = sys_get_temp_dir().'/'.$slug;
$url = 'http://localhost:18751/'.$section.'/'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101',
    'source_sha256'=>str_repeat('e',64),'language'=>$site->language,'url'=>$url,'publication_status'=>'draft'];
$values = ['title'=>'Een beschutte leeshoek',$titleField=>'Zonwering voor een leeshoek',$descriptionField=>'Zo houdt u de leeshoek koel en licht.'];
$plan = ['scope'=>[$site->id,$source->sectionId,$source->typeId,$source->id],'example'=>DraftWriter::captureExample($source),
    'values'=>$values,'omit_on_create'=>[]];
$verifyHead = static function (Entry $draft,string $seoTitle,string $description,string $heading): void {
    $token = Craft::$app->getTokens()->createPreviewToken(['preview/preview',['elementType'=>Entry::class,
        'canonicalId'=>$draft->getCanonicalId(),'siteId'=>$draft->siteId,'draftId'=>$draft->draftId]]);
    $preview = UrlHelper::urlWithToken('http://127.0.0.1/'.$draft->uri,$token);
    $html = file_get_contents($preview,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    $doc = new DOMDocument();
    $doc->loadHTML($html,LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $titles = $xpath->query('/html/head/title');
    $descriptions = $xpath->query('/html/head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
    if ($titles->length !== 1 || !str_contains($titles->item(0)->textContent,$seoTitle)
        || $descriptions->length !== 1 || $descriptions->item(0)->getAttribute('content') !== $description
        || $xpath->evaluate('string(//main//h1)') !== $heading) {
        throw new RuntimeException('Unexpected SEOmatic title, description or article heading: '.json_encode([
            $titles->length,$titles->item(0)?->textContent,$descriptions->length,$descriptions->item(0)?->getAttribute('content'),$xpath->evaluate('string(//main//h1)')]));
    }
};
try {
    $sectionSources = \InSpace\NovaCraft\NativeField::sectionSeoSources($source);
    $primary = [$titleField=>'title',$descriptionField=>'meta_description'];
    $suggested = $primary + ['alternateTitle'=>'title','alternateDescription'=>'meta_description'];
    if (\InSpace\NovaCraft\NativeField::initialSeoMappings($suggested,$sectionSources,[]) !== $primary
        || \InSpace\NovaCraft\NativeField::initialSeoMappings($suggested,[],[]) !== $suggested) {
        throw new RuntimeException('Unexpected initial mappings for inherited or unrecognized SEO sources.');
    }
    foreach (['SEO title'=>$titleField,'meta description'=>$descriptionField] as $property=>$handle) {
        $expected = $source->getFieldLayout()->getFieldByHandle($handle)->name.' ('.$handle.')';
        $fields = array_column($sectionSources,'fields','property')[$property] ?? [];
        if (($fields[0] ?? null) !== $expected || ($article && $property === 'SEO title' && end($fields) !== 'Entry title (title)')) {
            throw new RuntimeException('The metadata panel did not identify the configured section field order for '.$property);
        }
    }
    $id = DraftWriter::create($dir,$delivery,$plan,(string)$user->id);
    $draft = Entry::find()->id($id)->drafts(null)->status(null)->one();
    if (!$draft || !$draft->getIsUnpublishedDraft() || $draft->getUrl() !== $url) { throw new RuntimeException('Expected an unpublished article at the mapped route.'); }
    $verifyHead($draft,$values[$titleField],$values[$descriptionField],$values['title']);
    // Install an entry-level SEO field just for this fixture. Editors can override one property and inherit the rest.
    $field = new SeoSettings(['name'=>'Local article SEO','handle'=>'testSeo'.bin2hex(random_bytes(4))]);
    if (!Craft::$app->getFields()->saveField($field)) { throw new RuntimeException('Could not create the fixture SEO field.'); }
    $type = $draft->getType();
    $tab = $type->getFieldLayout()->getTabs()[0];
    $originalElements = $tab->getElements();
    $tab->setElements([...$originalElements,new CustomField($field)]);
    if (!Craft::$app->getEntries()->saveEntryType($type)) { throw new RuntimeException('Could not attach the SEO field.'); }
    $draft = Entry::find()->id($id)->drafts(null)->status(null)->one();
    $editorTitle = 'Leeshoek volgens de redactie';
    $draft->setFieldValue($field->handle,['metaGlobalVars'=>['seoTitle'=>$editorTitle],'metaBundleSettings'=>['seoTitleSource'=>'fromCustom']]);
    if (!Craft::$app->getElements()->saveElement($draft)) { throw new RuntimeException('Could not save the editorial override.'); }
    if (\InSpace\NovaCraft\NativeField::initialSeoMappings($suggested,$sectionSources,\InSpace\NovaCraft\NativeField::customSeoSources($draft))
        !== [$descriptionField=>'meta_description']) { throw new RuntimeException('A custom title should leave only the inherited description preselected.'); }
    $verifyHead($draft,$editorTitle,$values[$descriptionField],$values['title']);
    $next = ['id'=>'00000000-0000-4000-8000-000000000003','version_number'=>2,'content_item_version_id'=>'102','source_sha256'=>str_repeat('a',64)]+$delivery;
    $nextValues = [$descriptionField=>'Nieuwe beschrijving van de leeshoek.',$titleField=>'Nieuwe onderliggende titel']+$values;
    if (DraftWriter::create($dir,$next,['values'=>$nextValues]+$plan,(string)$user->id) !== $id) { throw new RuntimeException('Draft identity changed.'); }
    $verifyHead($draft,$editorTitle,$nextValues[$descriptionField],$values['title']);
    $sampleSlug = $slug.'-example';
    $sample = Craft::$app->getElements()->duplicateElement($source,['title'=>'Local SEO example','slug'=>$sampleSlug],false);
    if ($sample->getStatus() !== 'live' || $sample->slug !== $sampleSlug || $sample->id === $source->id) { throw new RuntimeException('Expected a separate local example.'); }
    $sample->setFieldValue($field->handle,['metaGlobalVars'=>['seoTitle'=>'Voorbeeldspecifieke titel'],'metaBundleSettings'=>['seoTitleSource'=>'fromCustom']]);
    if (!Craft::$app->getElements()->saveElement($sample)) { throw new RuntimeException('Could not configure the example override.'); }
    $sample = Entry::find()->id($sample->id)->siteId($site->id)->one();
    if (\InSpace\NovaCraft\NativeField::customSeoSources($sample) !== [['field'=>$field->name,'property'=>'SEO title']]) {
        throw new RuntimeException('The mapper did not distinguish the example title override from the inherited description.');
    }
    $captured = json_decode(json_encode(DraftWriter::captureExample($sample),JSON_THROW_ON_ERROR),true,flags:JSON_THROW_ON_ERROR);
    if (!isset($captured['fields'][$field->handle])) { throw new RuntimeException('Missing synchronized SEO settings.'); }
    $fallbackPlan = ['scope'=>[$site->id,$sample->sectionId,$sample->typeId,$sample->id],'values'=>$values,'omit_on_create'=>[]];
    $fallbackId = DraftWriter::create($dir,['url'=>$url.'-copy','url_id'=>'103','content_item_id'=>'14']+$delivery,$fallbackPlan,(string)$user->id);
    $copy = Entry::find()->id($fallbackId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$copy?->getIsUnpublishedDraft() || $copy->getFieldValue($titleField) !== $values[$titleField]) { throw new RuntimeException('Missing mapped title on the native review copy.'); }
    $verifyHead($copy,'Voorbeeldspecifieke titel',$values[$descriptionField],$values['title']);
    $sample->setFieldValue($field->handle,['metaGlobalVars'=>['seoDescription'=>'Deze beschrijving hoort bij het voorbeeld.'],
        'metaBundleSettings'=>['seoDescriptionSource'=>'fromCustom']]);
    if (!Craft::$app->getElements()->saveElement($sample)) { throw new RuntimeException('Could not change the example description.'); }
    $sample = Entry::find()->id($sample->id)->siteId($site->id)->one();
    if (\InSpace\NovaCraft\NativeField::customSeoSources($sample) !== [['field'=>$field->name,'property'=>'meta description']]) {
        throw new RuntimeException('The mapper did not identify the independent description override.');
    }
    $capturedId = DraftWriter::create($dir,['url'=>$url.'-snapshot','url_id'=>'104','content_item_id'=>'15']+$delivery,
        ['example'=>$captured]+$fallbackPlan,(string)$user->id);
    $snapshot = Entry::find()->id($capturedId)->siteId($site->id)->drafts(null)->status(null)->one();
    $verifyHead($snapshot,'Voorbeeldspecifieke titel',$values[$descriptionField],$values['title']);
    echo "Verified a synchronized SEOmatic example after its live metadata changed.\n";
    echo "Verified how a custom SEOmatic title on a live example renders on a new native draft.\n";
    echo "Verified inherited metadata, an editorial title override, and an independently updated inherited description on the same draft.\n";
} finally {
    if (isset($snapshot) && $snapshot->slug === $slug.'-snapshot') { Craft::$app->getElements()->deleteElement($snapshot); }
    if (isset($copy) && $copy->slug === $slug.'-copy') { Craft::$app->getElements()->deleteElement($copy); }
    if (isset($sample) && $sample && $sample->slug === $slug.'-example') { Craft::$app->getElements()->deleteElement($sample); }
    if (isset($draft) && $draft->slug === $slug) { Craft::$app->getElements()->deleteElement($draft); }
    if (isset($originalElements)) {
        $tab->setElements($originalElements);
        if (!Craft::$app->getEntries()->saveEntryType($type)) { throw new RuntimeException('Could not restore the fixture layout.'); }
    }
    if (isset($field) && $field->id) { Craft::$app->getFields()->deleteField($field); }
    if (!$article) {
        $bundle->metaGlobalVars->seoTitle = $previousTitle;
        $bundle->metaGlobalVars->seoDescription = $previousDescription;
        $bundles->updateMetaBundle($bundle,$site->id);
    }
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    if (is_dir($dir)) { rmdir($dir); }
}
