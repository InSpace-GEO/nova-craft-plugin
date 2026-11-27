<?php
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function (Throwable $error) { fwrite(STDERR,$error->getMessage().PHP_EOL); exit(1); });
$sites = Craft::$app->getSites();
$primary = $sites->getPrimarySite();
if (rtrim($primary->getBaseUrl(),'/') !== 'http://localhost:18751') { throw new RuntimeException('Requires the local Craft preview.'); }
$source = Entry::find()->siteId($primary->id)->section('inmeetadvies')->slug('twee-ramen')->one();
if (!$source) { throw new RuntimeException('Install the Inmeetadvies demo first.'); }
$site = $sites->getSiteByHandle('novaDutchPreview');
if (!$site) {
    $site = new Site(['name'=>'Nederlands atelier','handle'=>'novaDutchPreview','language'=>'nl-NL',
        'groupId'=>$primary->groupId,'baseUrl'=>'http://localhost:18751/nl/']);
    if (!$sites->saveSite($site)) { throw new RuntimeException(json_encode($site->getErrors())); }
}
$entries = Craft::$app->getEntries();
$section = $entries->getSectionByHandle('novaActueelBlog');
if (!$section) {
    $section = new Section(['name'=>'Actueel · Blog','handle'=>'novaActueelBlog','type'=>Section::TYPE_CHANNEL,'propagationMethod'=>PropagationMethod::None]);
    $section->setEntryTypes([$source->getType()]);
    $section->setSiteSettings([new Section_SiteSettings(['siteId'=>$site->id,'hasUrls'=>true,'uriFormat'=>'actueel/blog/{slug}',
        'template'=>'nova-demo/inmeetadvies','enabledByDefault'=>true])]);
    if (!$entries->saveSection($section)) { throw new RuntimeException(json_encode($section->getErrors())); }
}
$article = Entry::find()->siteId($site->id)->sectionId($section->id)->slug('zonwering-inmeten')->one();
if (!$article) {
    $article = new Entry(['siteId'=>$site->id,'sectionId'=>$section->id,'typeId'=>$source->typeId,
        'title'=>'Zonwering inmeten bij twee ramen','slug'=>'zonwering-inmeten','authorIds'=>$source->getAuthorIds()]);
    foreach (['serviceCopy','demoBody','bodyHeading','upstairsHeading','editorNote','browserCopy','searchSnippet'] as $field) {
        $article->setFieldValue($field,$source->getFieldValue($field));
    }
    $article->setFieldValue('meetbeeld',$source->meetbeeld->ids());
    if (!Craft::$app->getElements()->saveElement($article)) { throw new RuntimeException(json_encode($article->getErrors())); }
}
if (Craft::$app->getPlugins()->isPluginEnabled('seomatic')) {
    $bundles = \nystudio107\seomatic\Seomatic::$plugin->metaBundles;
    $bundle = $bundles->getContentMetaBundleForElement($article);
    $bundle->metaGlobalVars->seoTitle = '{{ entry.browserCopy ?: entry.title }}';
    $bundle->metaGlobalVars->seoDescription = '{{ entry.searchSnippet }}';
    $bundles->updateMetaBundle($bundle,$site->id);
}
Craft::$app->getProjectConfig()->flush();
echo $article->getUrl().PHP_EOL;
