<?php
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use InSpace\NovaCraft\DraftWriter;
use InSpace\NovaCraft\WaitingForOriginal;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
$sites = Craft::$app->getSites();
$primary = $sites->getPrimarySite();
if (rtrim($primary->getBaseUrl(),'/') !== 'http://localhost:18751') { throw new RuntimeException('Local Craft preview required.'); }
$regional = $sites->getSiteByHandle('novaFrenchPreview');
if (!$regional) {
    $regional = new Site(['name'=>'Atelier français','handle'=>'novaFrenchPreview','language'=>'fr','groupId'=>$primary->groupId,
        'baseUrl'=>'http://localhost:18751/fr/']);
    if (!$sites->saveSite($regional)) { throw new RuntimeException(json_encode($regional->getErrors())); }
}
$entries = Craft::$app->getEntries();
$example = Entry::find()->section('zonadvies')->slug('screens')->one();
$custom = in_array('--custom-sites',$argv,true);
$allSites = in_array('--all-sites',$argv,true);
$handle = $allSites ? 'atelierShared' : ($custom ? 'atelierSelections' : 'atelierInternational');
$prefix = $custom ? 'projets' : 'atelier';
$section = $entries->getSectionByHandle($handle);
if (!$section) {
    $section = new Section(['name'=>$allSites ? 'Atelier partagé' : ($custom ? 'Atelier par site' : 'Atelier international'),'handle'=>$handle,
        'type'=>Section::TYPE_CHANNEL,'propagationMethod'=>$allSites ? PropagationMethod::All : ($custom ? PropagationMethod::Custom : PropagationMethod::None)]);
    $section->setEntryTypes([$example->getType()]);
    $settings = [];
    foreach ([$primary,$regional] as $site) {
        $settings[] = new Section_SiteSettings(['siteId'=>$site->id,'hasUrls'=>true,'uriFormat'=>($allSites ? 'atelier-partage' : $prefix).'/{slug}','template'=>'nova-demo/zonadvies','enabledByDefault'=>true]);
    }
    $section->setSiteSettings($settings);
    if (!$entries->saveSection($section)) { throw new RuntimeException(json_encode($section->getErrors())); }
}
if ($allSites) {
    $entry = new Entry(['sectionId'=>$section->id,'typeId'=>$example->typeId,'siteId'=>$primary->id]);
    foreach ([null,DraftWriter::captureExample($example)] as $capture) {
        try { DraftWriter::checkSyncDesign($entry,$capture); throw new LogicException('Accepted an all-site design.'); }
        catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'selected Craft site only')) { throw $error; } }
    }
    echo "Rejected both live-example and captured designs for the all-site channel before synchronization.\n";
    return;
}
$slug = 'nova-family-'.bin2hex(random_bytes(8));
$actor = (string)Craft::$app->getUsers()->getUserByUsernameOrEmail('editor')->id;
$plan = ['scope'=>[$primary->id,$section->id,$example->typeId,0],'example'=>DraftWriter::captureExample($example),
    'values'=>['title'=>'Studio project'],'omit_on_create'=>[]];
$translated = ['scope'=>[$regional->id,$section->id,$example->typeId,0],'values'=>['title'=>'Projet en français']]+$plan;
$requested = in_array('--regional',$argv,true) ? 'en-US' : $primary->language;
$requestedTranslation = in_array('--regional',$argv,true) ? 'fr-BE' : 'fr';
$another = clone $regional;
$another->id = -1;
$another->language = 'fr-FR';
if (DraftWriter::acceptsLanguage('fr-BE',$regional,[$primary,$regional,$another])
    || DraftWriter::acceptsLanguage('fr-BE',$another,[$primary,$another])
    || !DraftWriter::acceptsLanguage('fr-FR',$another,[$primary,$regional,$another])) {
    throw new RuntimeException('An ambiguous or different regional site was selected.');
}
$url = rtrim($primary->getBaseUrl(),'/').'/'.$prefix.'/'.$slug;
$family = ['url_group_id'=>'55','primary_url_id'=>'100','primary_language'=>$requested,'primary_url'=>$url];
$source = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_family'=>$family,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>$requested,'url'=>$url,'publication_status'=>'publish'];
$member = ['id'=>'00000000-0000-4000-8000-000000000003','content_item_id'=>'20','url_id'=>'200','language'=>$requestedTranslation,
    'url'=>rtrim($regional->getBaseUrl(),'/').'/'.$prefix.'/'.$slug]+$source;
if (in_array('--legacy',$argv,true)) { unset($source['url_family']); }
$directory = sys_get_temp_dir().'/'.$slug;
$created = [];
try {
    try { DraftWriter::create($directory,$member,$translated,$actor,true); throw new LogicException('Created a translation without its original.'); }
    catch (WaitingForOriginal $e) { if ($e->family !== $family) { throw $e; } }
    foreach ([[$source,$plan],[$member,$translated]] as [$delivery,$design]) {
        $id = DraftWriter::create($directory,$delivery,$design,$actor,true);
        $entry = Entry::find()->id($id)->siteId($design['scope'][0])->one();
        if ($entry) { $created[] = $entry; }
        if (!$entry || $entry->title !== $design['values']['title'] || $entry->getUrl() !== $delivery['url']
            || DraftWriter::create($directory,$delivery,$design,$actor,true) !== $id) { throw new RuntimeException('Localized replay or native route mismatch.'); }
    }
    $updated = ['id'=>'00000000-0000-4000-8000-000000000004','content_item_version_id'=>'202','version_number'=>2]+$member;
    try { DraftWriter::create($directory,['language'=>'fr-CA']+$updated,$translated,$actor,true,true); throw new LogicException('A new region claimed an existing entry.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'delivery language')) { throw $e; } }
    $revision = DraftWriter::create($directory,$updated,['values'=>['title'=>'Projet révisé']]+$translated,$actor,true,true);
    if ($revision !== (string)$created[1]->id || Entry::find()->id($revision)->siteId($regional->id)->one()?->title !== 'Projet révisé'
        || Entry::find()->id($created[0]->id)->siteId($primary->id)->one()?->title !== 'Studio project') {
        throw new RuntimeException('Updating the French entry changed the wrong site or entry.');
    }
    try { DraftWriter::create($directory,['url'=>$member['url'].'-second','url_id'=>'201']+$member,$translated,$actor,true); throw new LogicException('Reserved two regional entries for one family.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'different entry owns')) { throw $e; } }
    if ($custom) {
        $shared = Entry::find()->id($revision)->siteId($regional->id)->one();
        $shared->setEnabledForSite([$primary->id=>true,$regional->id=>true]);
        if (!Craft::$app->getElements()->saveElement($shared)) { throw new RuntimeException('Could not share the editable fixture.'); }
        $sibling = Entry::find()->id($revision)->siteId($primary->id)->one();
        if (!$sibling) { throw new RuntimeException('Expected a propagated site variant.'); }
        $siblingTitle = $sibling->title;
        $next = ['id'=>'00000000-0000-4000-8000-000000000006','content_item_version_id'=>'203','version_number'=>3]+$member;
        try { DraftWriter::create($directory,$next,['values'=>['title'=>'Nouvelle version']]+$translated,$actor,true,true); throw new LogicException('Updated a shared entry.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'shared across Craft sites')) { throw $e; } }
        if (Entry::find()->id($revision)->siteId($primary->id)->one()?->title !== $siblingTitle
            || Entry::find()->id($revision)->siteId($regional->id)->one()?->title !== 'Projet révisé') { throw new RuntimeException('Rejected update changed a site.'); }

        $capture = null;
        $route = \InSpace\NovaCraft\TemplateSync::sectionRoute($shared,$capture);
        if (!$capture || ($route['path_prefix'] ?? null) !== '/fr/projets/') { throw new RuntimeException('Shared custom-site example lost its localized route.'); }
        DraftWriter::checkSyncDesign($shared,$capture);
        try { DraftWriter::checkSyncDesign($shared,null); throw new LogicException('Accepted duplication of a shared live example.'); }
        catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'selected Craft site only')) { throw $error; } }
    }
    echo "Verified translation-first handling, native original and French entry, site ownership, replay and conflicting regional destination.\n";
} finally {
    foreach ($created as $entry) { if ($entry->slug === $slug) { Craft::$app->getElements()->deleteElement($entry); } }
    foreach (glob($directory.'/*') as $file) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
