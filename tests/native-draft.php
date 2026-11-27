<?php
use craft\elements\Entry;
use InSpace\NovaCraft\DraftWriter;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
$site = Craft::$app->getSites()->getPrimarySite();
if (rtrim($site->getBaseUrl(), '/') !== 'http://localhost:18751') {
    throw new RuntimeException('This test requires the local Craft preview.');
}
$example = Entry::find()->section('zonadvies')->slug('screens')->one();
$actor = Craft::$app->getUsers()->getUserByUsernameOrEmail('editor');
if (!$example || !$actor) { throw new RuntimeException('Local fixtures missing.'); }
$dir = sys_get_temp_dir().'/nova-draft-'.bin2hex(random_bytes(10));
$slug = 'nova-test-'.bin2hex(random_bytes(6));
$uri = 'zonadvies/'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>$site->language,'url'=>'http://localhost:18751/'.$uri,'publication_status'=>'draft'];
$plan = ['scope'=>[$site->id,$example->sectionId,$example->typeId,$example->id],
    'values'=>['title'=>'Local review','bodyHeading'=>'Lokale inspectie','demoBody'=>'0','adviceLink'=>'https://example.org/review'],'url_fields'=>['adviceLink'],'omit_on_create'=>['editorNote']];
try {
    $regional = clone $site;
    $regional->id = -1;
    $regional->setBaseUrl('http://localhost:18751/zonadvies/');
    $sites = [$site,$regional];
    if (!DraftWriter::siteOwnsUrl($regional->id,$delivery['url'],$sites)
        || DraftWriter::siteOwnsUrl($site->id,$delivery['url'],$sites)
        || !DraftWriter::siteOwnsUrl($site->id,'http://localhost:18751/zonadvies-extra/test',$sites)) {
        throw new RuntimeException('Regional Craft URL ownership mismatch.');
    }
    $regional->setBaseUrl($site->getBaseUrl());
    if (DraftWriter::siteOwnsUrl($site->id,$delivery['url'],$sites) || DraftWriter::siteOwnsUrl($regional->id,$delivery['url'],$sites)) {
        throw new RuntimeException('Ambiguous Craft site bases resolved without a unique owner.');
    }
    $delivery['language'] = explode('-',str_replace('_','-',$site->language))[0];
    try { DraftWriter::create($dir,['language'=>'und-ZZ']+$delivery,$plan,(string)$actor->id); throw new LogicException('Accepted a different explicit region.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'delivery language')) { throw $e; } }
    $project = Entry::find()->section('atelierprojecten')->slug('keuken-aan-de-tuin')->one();
    $design = DraftWriter::captureExample($project);
    $html = $design['fields']['projectDetails']['value'] ?? '';
    if (!str_contains($html,'<strong>eikenhout</strong>') || !str_contains($html,'<a href=')) {
        throw new RuntimeException('Install the formatted project fixture.');
    }
    $richPlan = ['scope'=>[$site->id,$project->sectionId,$project->typeId,0],'example'=>$design,
        'values'=>['title'=>'Atelierontwerp'],'omit_on_create'=>[]];
    foreach ([false,true] as $omitRich) {
        $richPlan['omit_on_create'] = $omitRich ? ['projectDetails'] : [];
        $richUrl = 'http://localhost:18751/atelierprojecten/'.$slug.($omitRich ? '-omit' : '-keep');
        $richId = DraftWriter::create($dir,['url'=>$richUrl]+$delivery,$richPlan,(string)$actor->id);
        $richDraft = Entry::find()->id($richId)->drafts()->status(null)->one();
        try {
            if ((string)DraftWriter::fieldValue($richDraft,'projectDetails',$richPlan) !== ($omitRich ? '' : $html)) {
                throw new RuntimeException('CKEditor formatting or omission changed.');
            }
        } finally { Craft::$app->getElements()->deleteElement($richDraft); }
    }
    $heading = 'rich:projectDetails:h2:1';
    $firstArticle = '<h2>Inmeten</h2><p>Bekijk <a href="https://example.test/advies">ons advies</a>.</p>';
    $secondArticle = '<h2>Montage</h2><p>Een <strong>ander</strong> advies.</p><h3>Hoe werkt het?</h3><p>Een toelichting.</p>';
    if (!\InSpace\NovaCraft\RichText::validArticle($firstArticle) || !\InSpace\NovaCraft\RichText::validArticle($secondArticle)
        || \InSpace\NovaCraft\RichText::validArticle('<craft-entry></craft-entry>')) {
        throw new RuntimeException('Unexpected complete-article markup validation.');
    }
    $articlePlan = ['article_fields'=>['projectDetails'],'values'=>['projectDetails'=>$firstArticle],'omit_on_create'=>[]]+$richPlan;
    $articleDelivery = ['url'=>'http://localhost:18751/atelierprojecten/'.$slug.'-article']+$delivery;
    $articleId = DraftWriter::create($dir,$articleDelivery,$articlePlan,(string)$actor->id);
    $getArticle = static fn()=>Entry::find()->id($articleId)->drafts()->status(null)->one();
    try {
        $article = $getArticle();
        if (DraftWriter::fieldValue($article,'projectDetails',$articlePlan) !== $firstArticle) { throw new RuntimeException('Incomplete first article.'); }
        $article->setFieldValue('editorNote','Redactionele notitie');
        if (!Craft::$app->getElements()->saveElement($article)) { throw new RuntimeException('Editorial note save failed.'); }
        $second = ['id'=>craft\helpers\StringHelper::UUID(),'version_number'=>2,'content_item_version_id'=>'102']+$articleDelivery;
        $articlePlan['values']['projectDetails'] = $secondArticle;
        foreach ([$second,$second] as $attempt) {
            if (DraftWriter::create($dir,$attempt,$articlePlan,(string)$actor->id) !== $articleId) { throw new RuntimeException('Duplicate complete article.'); }
        }
        $article = $getArticle();
        if (DraftWriter::fieldValue($article,'projectDetails',$articlePlan) !== $secondArticle || $article->editorNote !== 'Redactionele notitie') {
            throw new RuntimeException('Complete article update or editorial note mismatch.');
        }
        $article->setFieldValue('projectDetails','<p>Handmatige correctie</p>');
        if (!Craft::$app->getElements()->saveElement($article)) { throw new RuntimeException('Editorial body save failed.'); }
        $third = ['id'=>craft\helpers\StringHelper::UUID(),'version_number'=>3,'content_item_version_id'=>'103']+$articleDelivery;
        try { DraftWriter::create($dir,$third,$articlePlan,(string)$actor->id); throw new LogicException('Editorial body overwritten.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'changed outside NOVA')) { throw $e; } }
        if (DraftWriter::fieldValue($getArticle(),'projectDetails',$articlePlan) !== '<p>Handmatige correctie</p>') { throw new RuntimeException('Lost manual body change.'); }
    } finally { Craft::$app->getElements()->deleteElement($getArticle()); }
    foreach ([false,true] as $editBeforeSecondVersion) {
        $optionalDelivery = ['url'=>$articleDelivery['url'].'-missing-'.(int)$editBeforeSecondVersion]+$articleDelivery;
        $optionalPlan = ['values'=>['title'=>'Voorlopig artikel']]+$articlePlan;
        $optionalId = DraftWriter::create($dir,$optionalDelivery,$optionalPlan,(string)$actor->id);
        $readOptional = static fn()=>Entry::find()->id($optionalId)->drafts()->status(null)->one();
        try {
            $draft = $readOptional();
            if (DraftWriter::fieldValue($draft,'projectDetails',$optionalPlan) !== $html) { throw new RuntimeException('Missing optional article cleared the example body.'); }
            if ($editBeforeSecondVersion) {
                $draft->setFieldValue('projectDetails','<p>Eigen inhoud</p>');
                if (!Craft::$app->getElements()->saveElement($draft)) { throw new RuntimeException('Could not save manual body.'); }
            }
            $optionalPlan['values']['projectDetails'] = $secondArticle;
            try {
                DraftWriter::create($dir,['url'=>$optionalDelivery['url']]+$second,$optionalPlan,(string)$actor->id);
                if ($editBeforeSecondVersion) { throw new LogicException('Replaced an independently edited optional body.'); }
            } catch (RuntimeException $error) {
                if (!$editBeforeSecondVersion || !str_contains($error->getMessage(),'changed outside NOVA')) { throw $error; }
            }
            if (DraftWriter::fieldValue($readOptional(),'projectDetails',$optionalPlan) !== ($editBeforeSecondVersion ? '<p>Eigen inhoud</p>' : $secondArticle)) {
                throw new RuntimeException('Incorrect subsequent optional article.');
            }
        } finally { Craft::$app->getElements()->deleteElement($readOptional()); }
    }
    $emphasis = 'rich:projectDetails:strong:1';
    $linkText = 'rich:projectDetails:a:1';
    $lead = 'rich:projectDetails:run-p:1';
    $tail = 'rich:projectDetails:run-p:2';
    $richPlan['values'] = [$heading=>'Materiaal & daglicht',$emphasis=>'essenhout',$lead=>'Gebruik'];
    $richPlan['omit_on_create'] = [$linkText,$tail];
    $richDelivery = ['url'=>'http://localhost:18751/atelierprojecten/'.$slug.'-detail']+$delivery;
    $richId = DraftWriter::create($dir,$richDelivery,$richPlan,(string)$actor->id);
    $richDraft = Entry::find()->id($richId)->drafts()->status(null)->one();
    try {
        $content = (string)DraftWriter::fieldValue($richDraft,'projectDetails',$richPlan);
        if (!str_contains($content,'<h2>Materiaal &amp; daglicht</h2>') || !str_contains($content,'<p>Gebruik <strong>essenhout</strong> </p>') || str_contains($content,'Bekijk de leeshoek')) {
            throw new RuntimeException('Wrong CKEditor element mapping or omission.');
        }
        $richDraft->setFieldValue('projectDetails','<p>Extra toelichting</p>'.$content);
        if (!Craft::$app->getElements()->saveElement($richDraft)) { throw new RuntimeException('Could not save editorial text.'); }
        $next = ['id'=>'00000000-0000-4000-8000-000000000081','version_number'=>2,'content_item_version_id'=>'102']+$richDelivery;
        $richPlan['values'][$heading] = 'Licht in de keuken';
        $richPlan['values'][$lead] = 'Probeer';
        $id = DraftWriter::create($dir,$next,$richPlan,(string)$actor->id);
        $updated = Entry::find()->id($id)->drafts()->status(null)->one();
        if (!str_contains($updated->getFieldValue('projectDetails')->getRawContent(),'<p>Probeer <strong>essenhout</strong> </p>') || (string)$id !== (string)$richId || !str_contains((string)$updated->getFieldValue('projectDetails')->getRawContent(),'<p>Extra toelichting</p><h2>Licht in de keuken</h2>')) {
            throw new RuntimeException('Craft lost editorial CKEditor content on update.');
        }
        $currentHtml = $updated->getFieldValue('projectDetails')->getRawContent();
        $updated->setFieldValue('projectDetails',$currentHtml.'<h2>Licht in de keuken</h2>');
        if (!Craft::$app->getElements()->saveElement($updated)) { throw new RuntimeException('Could not save duplicate heading.'); }
        $third = ['id'=>'00000000-0000-4000-8000-000000000082','version_number'=>3,'content_item_version_id'=>'103']+$next;
        $richPlan['values'][$heading] = 'Nieuwe titel';
        try { DraftWriter::create($dir,$third,$richPlan,(string)$actor->id); throw new LogicException('An ambiguous heading was overwritten.'); }
        catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'ambiguous')) { throw $error; } }
    } finally { Craft::$app->getElements()->deleteElement($richDraft); }
    echo "Formatted heading and inline text edits, omitted link and later editorial changes passed.\n";
    $href = 'rich:projectDetails:href:1';
    $formatted = '<p><a title="href=other" rel="nofollow" href="/voorbeeld"><strong>Bekijk</strong></a></p>';
    $targets = \InSpace\NovaCraft\RichText::fields('projectDetails',$formatted);
    $changed = \InSpace\NovaCraft\RichText::replace('projectDetails',$formatted,[$href=>'https://example.test/overzicht'],$targets,null);
    if ($changed !== str_replace('/voorbeeld','https://example.test/overzicht',$formatted)) { throw new RuntimeException('Link write changed other attributes or inline markup.'); }
    try { \InSpace\NovaCraft\RichText::replace('projectDetails',$formatted,[$href=>'javascript:alert(1)'],$targets,null); throw new LogicException('An invalid URL was accepted.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'HTTPS')) { throw $error; } }
    $richPlan['values'] = [$href=>'https://example.test/contact?a=1&b=2',$linkText=>'Contact opnemen'];
    $richPlan['omit_on_create'] = [];
    $richPlan['url_fields'] = [$href];
    $richDelivery['url'] .= '-link';
    $id = DraftWriter::create($dir,$richDelivery,$richPlan,(string)$actor->id);
    $linked = Entry::find()->id($id)->drafts()->status(null)->one();
    try {
        $after = (string)$linked->getFieldValue('projectDetails')->getRawContent();
        if (!str_contains($after,'href="https://example.test/contact?a=1&amp;b=2">Contact opnemen</a>')) { throw new RuntimeException('Lost formatted link destination or label.'); }
        $edited = str_replace('Contact opnemen','Redactioneel label',$after);
        $linked->setFieldValue('projectDetails',$edited);
        if (!Craft::$app->getElements()->saveElement($linked)) { throw new RuntimeException('Cannot edit local link label.'); }
        unset($richPlan['values'][$linkText]);
        $richPlan['values'][$href] = 'https://example.test/afspraak';
        $next['url'] = $richDelivery['url'];
        DraftWriter::create($dir,$next,$richPlan,(string)$actor->id);
        $updated = Entry::find()->id($id)->drafts()->status(null)->one();
        if (!str_contains($updated->getFieldValue('projectDetails')->getRawContent(),'href="https://example.test/afspraak">Redactioneel label</a>')) {
            throw new RuntimeException('Updating a CKEditor link changed the editorial label.');
        }
    } finally { Craft::$app->getElements()->deleteElement($linked); }
    $richPlan['values'] = [];
    $richPlan['omit_on_create'] = [$href];
    $richDelivery['url'] .= '-omit';
    $id = DraftWriter::create($dir,$richDelivery,$richPlan,(string)$actor->id);
    $unlinked = Entry::find()->id($id)->drafts()->status(null)->one();
    try {
        $after = $unlinked->getFieldValue('projectDetails')->getRawContent();
        if (str_contains($after,'href=') || !str_contains($after,'Bekijk de leeshoek')) { throw new RuntimeException('Omitting the formatted URL lost its label.'); }
    } finally { Craft::$app->getElements()->deleteElement($unlinked); }
    echo "CKEditor link URL and label, URL omission and independent editorial label on update passed.\n";
    $illustration = Entry::find()->section('atelierprojecten')->slug('screen-in-de-tuinkamer')->one();
    $pictureDesign = DraftWriter::captureExample($illustration);
    $pictureHtml = $pictureDesign['fields']['projectDetails']['value'];
    $alt = 'rich:projectDetails:alt:1';
    $withoutAlt = '<p><img src="/illustratie.png" width="320"></p>';
    $rawTargets = \InSpace\NovaCraft\RichText::fields('projectDetails',$withoutAlt);
    $added = \InSpace\NovaCraft\RichText::replace('projectDetails',$withoutAlt,[$alt=>'Doorsnede "A"'],$rawTargets,null);
    if ($added !== '<p><img alt="Doorsnede &quot;A&quot;" src="/illustratie.png" width="320"></p>') { throw new RuntimeException('Missing native image alt could not be populated.'); }
    $checkpoint = \InSpace\NovaCraft\RichText::checkpoint('projectDetails',$added,[$alt=>'Doorsnede "A"'],$rawTargets);
    try {
        \InSpace\NovaCraft\RichText::replace('projectDetails',str_replace('illustratie.png','ander.png',$added),[$alt=>'Nieuw'],$rawTargets,$checkpoint);
        throw new LogicException('An editor-replaced image received the old description.');
    } catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'changed')) { throw $error; } }
    $altText = 'Cassette met doek & twee geleiders';
    $picturePlan = ['example'=>$pictureDesign,'values'=>[$alt=>$altText],'omit_on_create'=>[]]+$richPlan;
    foreach ([false,true] as $omit) {
        $richDelivery['url'] .= '-image';
        if ($omit) { $picturePlan['values'] = []; $picturePlan['omit_on_create'] = [$alt]; }
        $pictureId = DraftWriter::create($dir,$richDelivery,$picturePlan,(string)$actor->id);
        $picture = Entry::find()->id($pictureId)->drafts()->status(null)->one();
        try {
            $expected = str_replace('Vooraanzicht van de zonwering',$omit ? '' : 'Cassette met doek &amp; twee geleiders',$pictureHtml);
            if (!str_contains($pictureHtml,'Vooraanzicht van de zonwering') || $picture->getFieldValue('projectDetails')->getRawContent() !== $expected) {
                throw new RuntimeException('Changing the image description changed the illustration.');
            }
            if (!$omit) {
                $caption = str_replace('De cassette boven de pui','Toelichting van de redactie',$expected);
                $picture->setFieldValue('projectDetails',$caption);
                if (!Craft::$app->getElements()->saveElement($picture)) { throw new RuntimeException('Could not edit the illustration caption.'); }
                $picturePlan['values'][$alt] = 'Bovenaanzicht';
                $next['url'] = $richDelivery['url'];
                DraftWriter::create($dir,$next,$picturePlan,(string)$actor->id);
                $updated = Entry::find()->id($pictureId)->drafts()->status(null)->one();
                if ($updated->getFieldValue('projectDetails')->getRawContent() !== str_replace('Cassette met doek &amp; twee geleiders','Bovenaanzicht',$caption)) {
                    throw new RuntimeException('Image update lost the edited caption.');
                }
            }
        } finally { Craft::$app->getElements()->deleteElement($picture); }
    }
    $src = 'rich:projectDetails:src:1';
    foreach (['<img src="a.png" srcset="b.png 2x" alt="A">','<picture><source srcset="b.png"><img src="a.png" alt="A"></picture>',
        '<img src="{asset:123:url}" alt="A">','<img src="a.png" data-src="b.png" alt="A">'] as $responsive) {
        $available = \InSpace\NovaCraft\RichText::fields('projectDetails',$responsive);
        if (!isset($available[$alt]) || isset($available[$src])) { throw new RuntimeException('A responsive or managed image offered a partial URL edit.'); }
    }
    $picturePlan['values'] = [$src=>'https://example.test/diagram.png',$alt=>'Nieuwe tekening'];
    $picturePlan['omit_on_create'] = [];
    $picturePlan['url_fields'] = [$src];
    $richDelivery['url'] .= '-url';
    $pictureId = DraftWriter::create($dir,$richDelivery,$picturePlan,(string)$actor->id);
    $picture = Entry::find()->id($pictureId)->drafts()->status(null)->one();
    try {
        $expected = str_replace([\InSpace\NovaCraft\RichText::fields('projectDetails',$pictureHtml)[$src]['text'], 'Vooraanzicht van de zonwering'],['https://example.test/diagram.png','Nieuwe tekening'],$pictureHtml);
        if ($picture->getFieldValue('projectDetails')->getRawContent() !== $expected) { throw new RuntimeException('Image replacement changed surrounding markup.'); }
        unset($picturePlan['values'][$alt]);
        $picturePlan['values'][$src] = 'https://example.test/revised.png';
        $next['url'] = $richDelivery['url'];
        DraftWriter::create($dir,$next,$picturePlan,(string)$actor->id);
        $picturePlan['values'] = [$alt=>'Bijgewerkte toelichting'];
        $third['url'] = $richDelivery['url'];
        DraftWriter::create($dir,$third,$picturePlan,(string)$actor->id);
        $updated = Entry::find()->id($pictureId)->drafts()->status(null)->one();
        if ($updated->getFieldValue('projectDetails')->getRawContent() !== str_replace(['diagram.png','Nieuwe tekening'],['revised.png','Bijgewerkte toelichting'],$expected)) {
            throw new RuntimeException('Image and alt mappings lost their identity after a URL-only update.');
        }
    } finally { Craft::$app->getElements()->deleteElement($picture); }
    $picturePlan['values'] = [];
    $picturePlan['omit_on_create'] = [$src,$alt];
    $richDelivery['url'] .= '-omit';
    $pictureId = DraftWriter::create($dir,$richDelivery,$picturePlan,(string)$actor->id);
    $picture = Entry::find()->id($pictureId)->drafts()->status(null)->one();
    try {
        $stored = $picture->getFieldValue('projectDetails')->getRawContent();
        if (str_contains($stored,'<img') || !str_contains($stored,'De cassette boven de pui')) { throw new RuntimeException('Image omission changed the wrong element.'); }
    } finally { Craft::$app->getElements()->deleteElement($picture); }
    $picturePlan['values'] = [$src=>'http://localhost:18751/nova-demo-assets/screen-profiel.png'];
    $picturePlan['omit_on_create'] = [];
    $richDelivery['url'] .= '-local';
    $pictureId = DraftWriter::create($dir,$richDelivery,$picturePlan,(string)$actor->id);
    $picture = Entry::find()->id($pictureId)->drafts()->status(null)->one();
    try {
        if (!str_contains((string)$picture->getFieldValue('projectDetails'),'/nova-demo-assets/screen-profiel.png')) {
            throw new RuntimeException('Mapped local asset URL is missing.');
        }
    } finally { Craft::$app->getElements()->deleteElement($picture); }
    echo "Formatted image URL, omission, alternate sources and independent versioned alt updates passed.\n";
    echo "CKEditor image description, decorative omission and editor caption preservation passed.\n";
    $project->setFieldValue('projectDetails','<craft-entry data-entry-id="123">&nbsp;</craft-entry>');
    if (DraftWriter::captureExample($project) !== null) { throw new RuntimeException('Embedded entry ownership was discarded.'); }
    echo "Captured CKEditor design, formatted link and heading, optional omission and embedded-entry fallback passed.\n";
    $material = Entry::find()->section('materiaalnotities')->slug('geolied-eiken')->one();
    $capture = $material ? DraftWriter::captureExample($material) : null;
    if (count($capture['fields']['materiaalstappen']['value'] ?? []) !== 2) { throw new RuntimeException('Install the local Matrix fixture.'); }
    $matrixPlan = ['scope'=>[$site->id,$material->sectionId,$material->typeId,0],
        'example'=>$capture,'values'=>['title'=>'Materiaaltest'],'omit_on_create'=>[]];
    [$first,$second] = $capture['matrixSources']['materiaalstappen'];
    $heading = "matrix:materiaalstappen:$second:title";
    $paragraph = "matrix:materiaalstappen:$second:demoBody";
    $omit = "matrix:materiaalstappen:$first:demoBody";
    [,$edge] = $capture['matrixSources']['@children'][$second]['controlepunten'];
    $edgeBody = "matrix:materiaalstappen:$second:controlepunten:$edge:demoBody";
    $matrixPlan['values'] += [$heading=>'Afwerking beoordelen',$paragraph=>'Vergelijk de nerven.'];
    $matrixPlan['omit_on_create'][] = $omit;
    $matrixPlan['example']['fields']['materiaalstappen']['value'][] = ['enabled'=>false,'title'=>'Verborgen materiaalstap']+$capture['fields']['materiaalstappen']['value'][0];
    $matrixUrl = 'http://localhost:18751/materiaalnotities/'.$slug;
    $matrixDelivery = ['url'=>$matrixUrl,'publication_status'=>'publish']+$delivery;
    $olderPlan = $matrixPlan;
    unset($olderPlan['example']['matrixSources']['@children'][$second]);
    $matrixDraftId = DraftWriter::create($dir,['url'=>$matrixUrl.'-draft']+$delivery,$olderPlan,(string)$actor->id);
    $matrixDraft = Entry::find()->id($matrixDraftId)->drafts(null)->status(null)->one();
    if (!$matrixDraft->getIsUnpublishedDraft() || $matrixDraft->materiaalstappen->status(null)->count() != 3) {
        throw new RuntimeException('The native draft lost its disabled Matrix block.');
    }
    $matrixId = DraftWriter::create($dir,$matrixDelivery,$matrixPlan,(string)$actor->id,true);
    $matrixPage = Entry::find()->id($matrixId)->siteId($site->id)->one();
    $blocks = $matrixPage->materiaalstappen->all();
    if (array_column($blocks,'title') !== ['Controleer het licht','Afwerking beoordelen']
        || trim((string)$blocks[0]->demoBody) !== '' || $blocks[1]->demoBody !== 'Vergelijk de nerven.'
        || array_intersect(array_column($blocks,'id'),$material->materiaalstappen->ids())
        || count(array_unique(array_column($blocks,'primaryOwnerId'))) !== 1 || $blocks[0]->primaryOwnerId != $matrixId) {
        throw new RuntimeException('Matrix publication lost block order, text or independent native ownership.');
    }
    $guest = file_get_contents('http://127.0.0.1/materiaalnotities/'.$slug,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n"]]));
    if (!str_contains($guest,'<p>Vergelijk de nerven.</p>') || str_contains($guest,'Verborgen materiaalstap')) {
        throw new RuntimeException('Matrix storefront visibility did not match the synchronized design.');
    }
    $blocks[1]->setFieldValue('demoBody','Bewaar deze redactionele correctie.');
    $checks = $blocks[1]->controlepunten->all();
    $reverse = array_reverse(array_column($checks,'id'));
    $blocks[1]->setFieldValue('controlepunten',['sortOrder'=>$reverse]);
    if (!Craft::$app->getElements()->saveElement($blocks[1])) { throw new RuntimeException('Could not save the local editorial change.'); }
    $matrixUpdate = ['id'=>'00000000-0000-4000-8000-000000000010','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('d',64)]+$matrixDelivery;
    DraftWriter::create($dir,$matrixUpdate,['values'=>['title'=>'Materiaaltest bijgewerkt',$heading=>'Eindcontrole',$edgeBody=>'Nieuwe randcontrole.']]+$matrixPlan,(string)$actor->id,true,true);
    $revisedBlock = Entry::find()->id($blocks[1]->id)->one();
    if ($revisedBlock->title !== 'Eindcontrole' || $revisedBlock->demoBody !== 'Bewaar deze redactionele correctie.') {
        throw new RuntimeException('Updating the parent overwrote an editorial Matrix change.');
    }
    $reordered = $revisedBlock->controlepunten->all();
    if (array_column($reordered,'id') !== $reverse || $reordered[0]->demoBody !== 'Nieuwe randcontrole.'
        || $reordered[1]->demoBody !== 'Volg de lijnen van het eiken.') {
        throw new RuntimeException('Nested Matrix update lost the editorial order or wrote to the wrong point.');
    }
    $revisedBlock->enabled = false;
    if (!Craft::$app->getElements()->saveElement($revisedBlock)) { throw new RuntimeException('Could not disable the mapped test block.'); }
    $third = ['id'=>'00000000-0000-4000-8000-000000000011','version_number'=>3,'content_item_version_id'=>'103']+$matrixUpdate;
    try {
        DraftWriter::create($dir,$third,['values'=>['title'=>'Should remain unchanged',$edgeBody=>'Wrong block']]+$matrixPlan,(string)$actor->id,true,true);
        throw new LogicException('Delivery accepted a disabled Matrix block.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'removed, disabled or changed')) { throw $e; } }
    if (Entry::find()->id($matrixId)->one()->title !== 'Materiaaltest bijgewerkt' || Entry::find()->id($blocks[0]->id)->one()->title !== 'Controleer het licht') {
        throw new RuntimeException('A rejected update changed the parent or another Matrix block.');
    }
    echo "Frozen Matrix entries retained their order, content and independent ownership on the public site.\n";
    $id = DraftWriter::create($dir,$delivery,$plan,(string)$actor->id);
    $draft = Entry::find()->id($id)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$draft || !$draft->getIsUnpublishedDraft() || $draft->uri !== $uri || $draft->title !== 'Local review'
        || $draft->bodyHeading !== 'Lokale inspectie' || $draft->demoBody !== '0' || trim((string)$draft->editorNote) !== ''
        || $draft->adviceLink?->serialize() !== array_replace($example->adviceLink->serialize(),['value'=>'https://example.org/review'])
        || $draft->adviceLink->getUrl() !== 'https://example.org/review#advies'
        || $draft->serviceCopy !== $example->serviceCopy || $draft->getAuthor()?->id !== $actor->id
        || DraftWriter::create($dir,$delivery,$plan,(string)$actor->id) !== $id) {
        throw new RuntimeException('Native draft or replay did not match.');
    }
    $omitPlan = $plan;
    unset($omitPlan['values']['adviceLink']);
    $omitPlan['omit_on_create'][] = 'adviceLink';
    $omitPlan['omit_on_create'][] = 'adviceEmail';
    $omitId = DraftWriter::create($dir,['url'=>$delivery['url'].'-omit']+$delivery,$omitPlan,(string)$actor->id);
    $omitted = Entry::find()->id($omitId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$omitted || $omitted->adviceLink !== null || !$example->adviceLink) { throw new RuntimeException('Link omission failed.'); }
    if ($omitted->adviceEmail !== null || $example->adviceEmail !== 'advies@example.test') { throw new RuntimeException('Email omission changed the example or kept its address.'); }
    $headers = get_headers('http://127.0.0.1/'.$uri,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    if (!preg_match('/^HTTP\/\S+ 404\b/', $headers[0] ?? '')) { throw new RuntimeException('Guest preview did not return 404.'); }
    try {
        DraftWriter::create($dir,['url'=>$example->getUrl()]+$delivery,$plan,(string)$actor->id);
        throw new LogicException('Occupied URL accepted.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'already in use')) { throw $e; } }
    $recordPath = $dir.'/'.hash('sha256',json_encode([$site->id,$uri],JSON_THROW_ON_ERROR));
    $record = json_decode(file_get_contents($recordPath),true,flags:JSON_THROW_ON_ERROR);
    unset($record['committed']);
    file_put_contents($recordPath,json_encode($record,JSON_THROW_ON_ERROR));
    if (DraftWriter::create($dir,$delivery,$plan,(string)$actor->id) !== $id
        || empty(json_decode(file_get_contents($recordPath),true)['committed'])) {
        throw new RuntimeException('Could not recover after interruption.');
    }
    $capture = DraftWriter::captureExample($draft);
    if (!$capture) { throw new RuntimeException('Expected a capturable local entry layout.'); }
    if ((float)$capture['fields']['maxWidthMetres']['value'] !== 3.25 || $capture['fields']['motorIncluded']['value'] !== false) {
        throw new RuntimeException('Product specifications changed during capture.');
    }
    $frozenPlan = ['example'=>$capture]+$plan;
    $assetIds = $capture['fields']['adviesBeelden']['value'];
    if (count($assetIds) !== 1 || !$example->adviesBeelden->one()) { throw new RuntimeException('Install the screen asset fixture.'); }
    $related = $capture['fields']['demoArtikelen']['value'];
    $themes = $capture['fields']['adviesThemas']['value'];
    if (count($related) !== 2 || count($themes) !== 1) { throw new RuntimeException('Install the ordered relation fixtures.'); }
    $missingImage = $frozenPlan;
    $missingImage['example']['fields']['adviesBeelden']['value'] = [2147483647];
    try {
        DraftWriter::create($dir,['publication_status'=>'publish','url'=>$delivery['url'].'-missing-image']+$delivery,$missingImage,(string)$actor->id,true);
        throw new LogicException('Published a design with a missing asset.');
    } catch (RuntimeException $error) {
        if (Entry::find()->siteId($site->id)->slug($slug.'-missing-image')->status(null)->exists()) {
            throw new LogicException('Missing asset left a partial entry.');
        }
    }
    $invalid = $frozenPlan;
    $invalid['example']['fields']['maxWidthMetres']['value'] = 3.255;
    try {
        DraftWriter::create($dir,['url'=>$delivery['url'].'-invalid-number']+$delivery,$invalid,(string)$actor->id);
        throw new LogicException('Accepted a snapshot that would lose decimal precision.');
    } catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'captured number')) { throw $error; } }
    $frozenPlan['scope'][3] = $draft->id;
    unset($frozenPlan['values']['title']);
    $draft->title = 'Changed after sync';
    $draft->setFieldValues(['maxWidthMetres'=>2.10,'motorIncluded'=>true,'demoArtikelen'=>array_reverse($related),'adviesThemas'=>[]]);
    if (!Craft::$app->getElements()->saveElement($draft) || !Craft::$app->getElements()->deleteElement($draft)) { throw new RuntimeException('Could not edit and remove the test draft.'); }
    $draft = null;
    try {
        DraftWriter::create($dir,$delivery,$plan,(string)$actor->id);
        throw new LogicException('Recreated an externally removed draft.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'was removed')) { throw $e; } }
    $frozenId = DraftWriter::create($dir,['url'=>$delivery['url'].'-frozen']+$delivery,$frozenPlan,(string)$actor->id);
    $frozen = Entry::find()->id($frozenId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$frozen || !$frozen->getIsUnpublishedDraft() || $frozen->title !== 'Local review'
        || $frozen->serviceCopy !== $example->serviceCopy || $frozen->adviceLink?->getUrl() !== 'https://example.org/review#advies'
        || $frozen->bodyHeading !== 'Lokale inspectie' || trim((string)$frozen->editorNote) !== ''
        || (float)$frozen->maxWidthMetres !== 3.25 || $frozen->motorIncluded !== false) {
        throw new RuntimeException('The captured Craft entry lost its field data.');
    }
    echo "Craft captured title, text and Link settings survived example edit and deletion\n";
    if (array_map('intval',$frozen->demoArtikelen->ids()) !== $related || array_map('intval',$frozen->adviesThemas->ids()) !== $themes) {
        throw new RuntimeException('The frozen example lost its ordered entries or selected categories.');
    }
    $next = ['id'=>'00000000-0000-4000-8000-000000000005','version_number'=>2,'content_item_version_id'=>'102',
        'url'=>$delivery['url'].'-frozen','source_sha256'=>str_repeat('a',64)]+$delivery;
    $nextPlan = ['values'=>['bodyHeading'=>'Tweede advies']]+$frozenPlan;
    $journal = $dir.'/'.hash('sha256',json_encode([$site->id,$frozen->uri],JSON_THROW_ON_ERROR));
    $prior = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    $prior['pending'] = ['identity'=>[$next['site_id'],$next['url_id'],$next['id'],$next['content_item_version_id'],$next['source_sha256']],
        'before'=>hash('sha256',json_encode([['bodyHeading'=>$frozen->bodyHeading],false],JSON_THROW_ON_ERROR))];
    file_put_contents($journal,json_encode($prior,JSON_THROW_ON_ERROR));
    $frozen->setFieldValues(['bodyHeading'=>'Redactionele correctie','demoArtikelen'=>array_reverse($related),'adviesThemas'=>[]]);
    if (!Craft::$app->getElements()->saveElement($frozen)) { throw new RuntimeException('Could not prepare editorial edit.'); }
    try { DraftWriter::create($dir,$next,$nextPlan,(string)$actor->id); throw new LogicException('Lost a concurrent editorial change.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'during update recovery')) { throw $e; } }
    $frozen->setFieldValue('bodyHeading','Lokale inspectie');
    if (!Craft::$app->getElements()->saveElement($frozen)) { throw new RuntimeException('Could not restore draft heading.'); }
    if (DraftWriter::create($dir,$next,$nextPlan,(string)$actor->id) !== $frozenId) { throw new RuntimeException('Updated a different draft.'); }
    $saved = Entry::find()->id($frozenId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$saved->getIsUnpublishedDraft() || $saved->bodyHeading !== 'Tweede advies') { throw new RuntimeException('Lost draft status or updated heading.'); }
    file_put_contents($journal,json_encode($prior,JSON_THROW_ON_ERROR));
    if (DraftWriter::create($dir,$next,$nextPlan,(string)$actor->id) !== $frozenId ||
        isset(json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR)['pending'])) { throw new RuntimeException('Could not recognize applied update.'); }
    echo "Draft update recovery preserved a conflicting edit and recognized the completed native save.\n";
    $afterUpdate = Entry::find()->id($frozenId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (array_map('intval',$afterUpdate->demoArtikelen->ids()) !== array_reverse($related) || $afterUpdate->adviesThemas->ids()) {
        throw new RuntimeException('A mapped text update reverted editorial relationship changes.');
    }
    $frozenImage = Entry::find()->id($frozenId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$frozenImage || array_map('intval',$frozenImage->adviesBeelden->ids()) !== $assetIds) {
        throw new RuntimeException('Frozen draft lost its reference to the original image.');
    }
    $primary = ['publication_status'=>'publish','url'=>$delivery['url'].'-live']+$delivery;
    $family = ['url_group_id'=>'55','primary_url_id'=>$primary['url_id'],'primary_language'=>$primary['language'],'primary_url'=>$primary['url']];
    $primary['url_family'] = $family;
    $publishedId = DraftWriter::create($dir,$primary,$plan,(string)$actor->id,true);
    $index = $dir.'/family-'.hash('sha256',json_encode([$plan['origin'] ?? null,$primary['site_id'],$family['url_group_id']],JSON_THROW_ON_ERROR));
    $pin = json_decode(file_get_contents($index),true,flags:JSON_THROW_ON_ERROR);
    unlink($index); // Simulate an interrupted family-index write after the native UID was reserved.
    if (DraftWriter::create($dir,$primary,$plan,(string)$actor->id,true) !== $publishedId
        || json_decode(file_get_contents($index),true,flags:JSON_THROW_ON_ERROR) !== $pin) { throw new RuntimeException('Original entry changed on replay.'); }
    foreach ([['primary_url'=>$primary['url'].'-mismatch'],['primary_language'=>'und'],['primary_url_id'=>'991']] as $mismatch) {
        try { DraftWriter::create($dir,['url_family'=>$mismatch+$family]+$primary,$plan,(string)$actor->id,true); throw new LogicException('Accepted mismatched original metadata.'); }
        catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'family identity') && !str_contains($expected->getMessage(),'linked Craft translation')) { throw $expected; } }
    }
    $another = $primary['url'].'-other';
    foreach ([['url'=>$another,'url_family'=>['primary_url'=>$another]+$family],['url_family'=>['url_group_id'=>'56']+$family]] as $change) {
        try { DraftWriter::create($dir,$change+$primary,$plan,(string)$actor->id,true); throw new LogicException('Reassigned an original entry.'); }
        catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'already')) { throw $expected; } }
    }
    $live = Entry::find()->id($publishedId)->siteId($site->id)->one();
    if (!$live || $live->getStatus() !== Entry::STATUS_LIVE || !$live->getIsCanonical() || $live->bodyHeading !== 'Lokale inspectie') {
        throw new RuntimeException('Publishing from a live example did not create a live canonical entry.');
    }
    echo "Craft native draft, field preservation, omission, actor, replay, URL collision and guest visibility passed\n";
    $relationPlan = ['example'=>DraftWriter::captureExample($example),'omit_on_create'=>['demoArtikelen','adviesThemas','adviesBeelden']]+$plan;
    $relationDelivery = ['publication_status'=>'publish','url'=>$delivery['url'].'-relations']+$delivery;
    $relationId = DraftWriter::create($dir,$relationDelivery,$relationPlan,(string)$actor->id,true);
    $relationEntry = Entry::find()->id($relationId)->siteId($site->id)->one();
    if (!$relationEntry || $relationEntry->demoArtikelen->ids() || $relationEntry->adviesThemas->ids() || $relationEntry->adviesBeelden->ids()) {
        throw new RuntimeException('Craft did not omit the configured relationships on creation.');
    }
    $relationEntry->setFieldValues(['adviesBeelden'=>$assetIds,'demoArtikelen'=>array_reverse($related),'adviesThemas'=>$themes]);
    if (!Craft::$app->getElements()->saveElement($relationEntry)) { throw new RuntimeException('Could not set editorial relationships.'); }
    $update = ['url'=>$relationDelivery['url'],'publication_status'=>'publish']+$next;
    DraftWriter::create($dir,$update,['values'=>['bodyHeading'=>'Nieuw advies']]+$relationPlan,(string)$actor->id,true,true);
    $relationEntry = Entry::find()->id($relationId)->siteId($site->id)->one();
    if (array_map('intval',$relationEntry->adviesBeelden->ids()) !== $assetIds || array_map('intval',$relationEntry->demoArtikelen->ids()) !== array_reverse($related) || array_map('intval',$relationEntry->adviesThemas->ids()) !== $themes) {
        throw new RuntimeException('A later delivery cleared editorial relationships.');
    }
    $settings = $live->adviceLink->serialize();
    $labelDelivery = ['url'=>$delivery['url'].'-live','publication_status'=>'publish']+$next;
    $labelPlan = ['values'=>['label:adviceLink'=>'Bekijk alle opties'],'omit_on_create'=>[]]+$plan;
    DraftWriter::create($dir,$labelDelivery,$labelPlan,(string)$actor->id,true,true);
    $savedLink = Entry::find()->id($publishedId)->one()->adviceLink;
    if ($savedLink->serialize() !== array_replace($settings,['label'=>'Bekijk alle opties'])) {
        throw new RuntimeException('A label-only update changed another native link property.');
    }
    $exampleDraft = Entry::find()->section('inmeetadvies')->slug('proefmeting')->drafts()->status(null)->one();
    if (!$exampleDraft?->getIsUnpublishedDraft()) { throw new RuntimeException('Install the unpublished measurement example.'); }
    $image = \craft\elements\Asset::find()->volume('novaDemoMedia')->filename('screen-profiel.png')->one();
    $imageUrl = \InSpace\NovaCraft\NativeField::imageUrl($image,$site->id);
    $imageVolume = $image->getVolume()->uid;
    $restricted = clone $exampleDraft->getFieldLayout()->getFieldByHandle('meetbeeld');
    $restricted->on($restricted::EVENT_DEFINE_SELECTION_CRITERIA, static function ($event) use ($actor) {
        if ((int)Craft::$app->getUser()->id !== (int)$actor->id) { throw new LogicException('Selection used another user.'); }
        $event->criteria = ['volumeId'=>-1];
    });
    try { \InSpace\NovaCraft\NativeField::resolveImage($restricted,$imageVolume,$imageUrl,$actor,$site->id); throw new LogicException('Overrode a field selection restriction.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'existing image')) { throw $error; } }
    $draftDesign = DraftWriter::captureExample($exampleDraft);
    $draftPlan = ['scope'=>[$site->id,$exampleDraft->sectionId,$exampleDraft->typeId,$exampleDraft->id],'example'=>$draftDesign,
        'values'=>['bodyHeading'=>'Nieuwe proefopstelling','meetbeeld'=>$imageUrl],'asset_volumes'=>['meetbeeld'=>$imageVolume],
        'url_fields'=>['meetbeeld'],'omit_on_create'=>[]];
    $reviewUrl = rtrim($site->getBaseUrl(),'/').'/inmeetadvies/'.$slug.'-review';
    $reviewId = DraftWriter::create($dir,['url'=>$reviewUrl]+$delivery,$draftPlan,(string)$actor->id);
    $review = Entry::find()->id($reviewId)->drafts()->status(null)->one();
    try {
        if ((int)$review->meetbeeld->one()?->id !== (int)$image->id) { throw new RuntimeException('The draft did not retain the mapped image.'); }
        $review->setFieldValue('meetbeeld',[]);
        if (!Craft::$app->getElements()->saveElement($review)) { throw new RuntimeException('Could not clear the fixture image.'); }
        $nextImage = ['version_number'=>2,'content_item_version_id'=>'102','url'=>$reviewUrl]+$delivery;
        $invalid = $draftPlan;
        $invalid['values']['meetbeeld'] = 'https://example.test/screen-profiel.png';
        try { DraftWriter::create($dir,$nextImage,$invalid,(string)$actor->id); throw new LogicException('An unknown asset URL was accepted.'); }
        catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'existing image')) { throw $error; } }
        if (DraftWriter::create($dir,$nextImage,$draftPlan,(string)$actor->id) !== $reviewId
            || (int)Entry::find()->id($reviewId)->drafts()->status(null)->one()->meetbeeld->one()?->id !== (int)$image->id) {
            throw new RuntimeException('Updating the mapped native image failed.');
        }
        if (!$review?->getIsUnpublishedDraft() || $review->id === $exampleDraft->id || $review->bodyHeading !== 'Nieuwe proefopstelling'
            || $review->upstairsHeading !== 'Controle bij het bovenraam' || Entry::find()->id($exampleDraft->id)->drafts()->status(null)->one()?->bodyHeading !== 'De proefopstelling') {
            throw new RuntimeException('The draft-based design did not create an independent review entry.');
        }
    } finally {
        if ($review && $review->id !== $exampleDraft->id && $review->slug === $slug.'-review') { Craft::$app->getElements()->deleteElement($review); }
    }
    $measurement = Entry::find()->section('inmeetadvies')->slug('twee-ramen')->one();
    $capture = DraftWriter::captureExample($measurement);
    $downstairs = $capture['fields']['bodyHeading'];
    $upstairs = $capture['fields']['upstairsHeading'];
    if ($downstairs['uid'] !== $upstairs['uid'] || $downstairs['instance'] === $upstairs['instance']) {
        throw new RuntimeException('Expected two independent layout instances of the same Craft field.');
    }
    $instancePlan = ['scope'=>[$site->id,$measurement->sectionId,$measurement->typeId,$measurement->id],
        'values'=>['upstairsHeading'=>'Eerste verdieping','browserCopy'=>'Inmeten & bestellen','searchSnippet'=>'Controleer beide raamopeningen.'],'omit_on_create'=>[],
        'instances'=>['upstairsHeading'=>$upstairs['instance']]];
    $instanceDelivery = ['url'=>rtrim($site->getBaseUrl(),'/').'/inmeetadvies/'.$slug,'publication_status'=>'publish']+$delivery;
    $instancePlan['values']['meetbeeld'] = $imageUrl;
    $instancePlan['asset_volumes'] = ['meetbeeld'=>$imageVolume];
    $instancePlan['url_fields'] = ['meetbeeld'];
    $swapped = ['instances'=>['upstairsHeading'=>$downstairs['instance']]]+$instancePlan;
    try { DraftWriter::create($dir,$instanceDelivery,$swapped,(string)$actor->id,true); throw new LogicException('Accepted a different field instance.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'field instance changed')) { throw $e; } }
    $instancePlan['example'] = $capture;
    $instancePlan['values']['title'] = 'Inmeten voor nieuwe screens';
    $instancePlan['values']['serviceCopy'] = 'Zo meet u twee verschillende ramen.';
    $cardQuery = static function (): DOMXPath {
        $html = file_get_contents('http://127.0.0.1/nova-demo/artikelen',false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
        $document = new DOMDocument();
        $document->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        if ($xpath->evaluate('string(//main/h1)') !== 'Artikelen over inmeten') { throw new RuntimeException('Missing article listing.'); }
        return $xpath;
    };
    $card = '//main/article[h2/a[@href="'.$instanceDelivery['url'].'"]]';
    $draftDelivery = ['publication_status'=>'draft']+$instanceDelivery;
    $instanceId = DraftWriter::create($dir,$draftDelivery,$instancePlan,(string)$actor->id);
    $instance = Entry::find()->id($instanceId)->siteId($site->id)->drafts(null)->status(null)->one();
    if (!$instance?->getIsUnpublishedDraft() || $cardQuery()->query($card)->length !== 0) { throw new RuntimeException('Draft visibility on the article listing is incorrect.'); }
    $promotion = ['url'=>$instanceDelivery['url'],'publication_status'=>'publish']+$next;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        if (DraftWriter::create($dir,$promotion,$instancePlan,(string)$actor->id,true,true) !== $instanceId) { throw new RuntimeException('Article identity changed on promotion or replay.'); }
    }
    $instance = Entry::find()->id($instanceId)->siteId($site->id)->one();
    $listing = $cardQuery();
    if ($listing->query($card)->length !== 1 || $listing->evaluate('string('.$card.'/h2/a)') !== $instancePlan['values']['title']
        || $listing->evaluate('string('.$card.'/p)') !== $instancePlan['values']['serviceCopy']
        || parse_url($listing->evaluate('string('.$card.'/img/@src)'),PHP_URL_PATH) !== parse_url($imageUrl,PHP_URL_PATH)
        || $listing->evaluate('string('.$card.'/time/@datetime)') !== $instance->postDate->format('Y-m-d')) {
        throw new RuntimeException('Published article did not render one complete listing card after replay.');
    }
    echo "Verified hidden draft, promotion and one public listing card after replay with the mapped title, summary, image, date and link.\n";
    $html = file_get_contents('http://127.0.0.1/'.$instance->uri,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    if (!str_contains($html,'<h2>Benedenraam</h2>') || !str_contains($html,'<h2>Eerste verdieping</h2>')
        || $instance->upstairsHeading !== 'Eerste verdieping' || $measurement->upstairsHeading !== 'Bovenraam') {
        throw new RuntimeException('Publication changed the wrong instance of the shared field.');
    }
    $page = new DOMDocument();
    $page->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($page);
    $titles = $xpath->query('/html/head/title');
    $descriptions = $xpath->query('/html/head/meta[@name="description"]');
    if ($titles->length !== 1 || !str_contains($titles->item(0)->textContent,$instancePlan['values']['browserCopy'])
        || $descriptions->length !== 1 || $descriptions->item(0)->getAttribute('content') !== $instancePlan['values']['searchSnippet']) {
        throw new RuntimeException('Expected one mapped SEO title and one mapped description in the published article head.');
    }
    $imageSrc = $xpath->evaluate('string(//main/figure/img/@src)');
    if ((int)$instance->meetbeeld->one()?->id !== (int)$image->id || parse_url($imageSrc,PHP_URL_PATH) !== parse_url($imageUrl,PHP_URL_PATH)) {
        throw new RuntimeException('Published page did not render the mapped asset.');
    }
    echo "Verified independent handles, identity drift rejection and published output for repeated Craft field instances.\n";
} finally {
    if (isset($relationEntry) && $relationEntry && $relationEntry->slug === $slug.'-relations') { Craft::$app->getElements()->deleteElement($relationEntry); }
    if (isset($matrixDraft) && $matrixDraft && $matrixDraft->getIsUnpublishedDraft() && $matrixDraft->slug === $slug.'-draft') {
        Craft::$app->getElements()->deleteElement($matrixDraft);
    }
    if (isset($matrixPage) && $matrixPage && $matrixPage->slug === $slug && $matrixPage->sectionId === $material->sectionId) {
        Craft::$app->getElements()->deleteElement($matrixPage);
    }
    if (isset($instance) && $instance->slug === $slug && $instance->sectionId === $measurement->sectionId) { Craft::$app->getElements()->deleteElement($instance); }
    if (isset($live) && $live && $live->slug === $slug.'-live') { Craft::$app->getElements()->deleteElement($live); }
    if (isset($frozen) && $frozen && $frozen->getIsUnpublishedDraft() && $frozen->slug === $slug.'-frozen') {
        Craft::$app->getElements()->deleteElement($frozen);
    }
    if (isset($omitted) && $omitted && $omitted->getIsUnpublishedDraft() && $omitted->slug === $slug.'-omit') {
        Craft::$app->getElements()->deleteElement($omitted);
    }
    if (isset($draft) && $draft && $draft->getIsUnpublishedDraft() && $draft->slug === $slug) {
        Craft::$app->getElements()->deleteElement($draft);
    }
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    if (is_dir($dir)) { rmdir($dir); }
}
