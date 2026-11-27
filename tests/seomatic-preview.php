<?php
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use InSpace\NovaCraft\DraftWriter;
use nystudio107\seomatic\Seomatic;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function (Throwable $error) { fwrite(STDERR,$error->getMessage().PHP_EOL); exit(1); });
$site = Craft::$app->getSites()->getPrimarySite();
if (rtrim($site->getBaseUrl(),'/') !== 'http://localhost:18751' || !Craft::$app->getPlugins()->isPluginEnabled('seomatic')) {
    throw new RuntimeException('Requires the local Craft preview with SEOmatic enabled.');
}
$source = Entry::find()->section('atelierprojecten')->slug('leeshoek')->one();
$user = Craft::$app->getUsers()->getUserByUsernameOrEmail('editor');
$bundles = Seomatic::$plugin->metaBundles;
$bundle = $bundles->getContentMetaBundleForElement($source);
// Configure the local section as a site integrator would in Content SEO.
$bundle->metaGlobalVars->seoTitle = '{{ entry.seoTitle }}';
$bundle->metaGlobalVars->seoDescription = '{{ entry.metaDescription }}';
$bundles->updateMetaBundle($bundle,$site->id);
$slug = 'nova-seomatic-'.bin2hex(random_bytes(6));
$dir = sys_get_temp_dir().'/'.$slug;
$url = 'http://localhost:18751/atelierprojecten/'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101',
    'source_sha256'=>str_repeat('e',64),'language'=>$site->language,'url'=>$url,'publication_status'=>'draft'];
$values = ['title'=>'Een beschutte leeshoek','seoTitle'=>'Zonwering voor een leeshoek','metaDescription'=>'Zo houdt u de leeshoek koel en licht.'];
$plan = ['scope'=>[$site->id,$source->sectionId,$source->typeId,$source->id],'example'=>DraftWriter::captureExample($source),
    'values'=>$values,'omit_on_create'=>[]];
$id = DraftWriter::create($dir,$delivery,$plan,(string)$user->id);
$draft = Entry::find()->id($id)->drafts(null)->status(null)->one();
try {
    if (!$draft || !$draft->getIsUnpublishedDraft() || $draft->getUrl() !== $url) { throw new RuntimeException('Expected an unpublished article at the mapped route.'); }
    $token = Craft::$app->getTokens()->createPreviewToken(['preview/preview',['elementType'=>Entry::class,
        'canonicalId'=>$draft->getCanonicalId(),'siteId'=>$draft->siteId,'draftId'=>$draft->draftId]]);
    $preview = UrlHelper::urlWithToken('http://127.0.0.1/'.$draft->uri,$token);
    $html = file_get_contents($preview,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    $doc = new DOMDocument();
    $doc->loadHTML($html,LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $titles = $xpath->query('/html/head/title');
    $descriptions = $xpath->query('/html/head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
    if ($titles->length !== 1 || !str_contains($titles->item(0)->textContent,$values['seoTitle'])
        || $descriptions->length !== 1 || $descriptions->item(0)->getAttribute('content') !== $values['metaDescription']
        || $xpath->evaluate('string(//main//h1)') !== $values['title']) {
        throw new RuntimeException('Expected one inherited SEOmatic title, description and the separate article heading; observed '.json_encode([
            $titles->length,$titles->item(0)?->textContent,$descriptions->length,$descriptions->item(0)?->getAttribute('content'),$xpath->evaluate('string(//main//h1)')]));
    }
    echo "Verified SEOmatic-rendered title, description and separate H1 in a native unpublished NOVA draft.\n";
} finally {
    if ($draft && $draft->slug === $slug) { Craft::$app->getElements()->deleteElement($draft); }
}
