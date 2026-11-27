<?php

use craft\elements\Entry;
use craft\elements\Category;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\TitleField;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;

require '/app/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$sites = Craft::$app->getSites();
$site = $sites->getPrimarySite();
if (rtrim($site->getBaseUrl(), '/') !== 'http://localhost:18751') {
    throw new RuntimeException('This fixture requires the local preview site.');
}
$entries = Craft::$app->getEntries();
$fields = Craft::$app->getFields();
$fixtures = json_decode(file_get_contents(__DIR__ . '/nova-demo/entries.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($fixtures as $fixture) {
    $type = $entries->getEntryTypeByHandle($fixture['type']);
    $type ??= new EntryType(['name' => $fixture['title'], 'handle' => $fixture['type']]);
    $newHeadings = !$type->id || !$type->getFieldLayout()->getFieldByHandle('bodyHeading');
    $withLink = $fixture['slug'] === 'zonadvies';
    $addLink = $withLink && (!$type->id || !$type->getFieldLayout()->getFieldByHandle('adviceLink'));
    $specs = $withLink ? [
        'maxWidthMetres'=>[\craft\fields\Number::class,['name'=>'Maximale breedte in meters','decimals'=>2],3.25],
        'motorIncluded'=>[\craft\fields\Lightswitch::class,['name'=>'Motor inbegrepen'],false],
        'adviceEmail'=>[\craft\fields\Email::class,['name'=>'E-mailadres voor advies'],'advies@example.test'],
        'measureContact'=>[\craft\fields\Link::class,['name'=>'Afspraak per e-mail','types'=>['email'],'showLabelField'=>true],
            ['type'=>'email','value'=>'mailto:meten@example.test?subject=Inmeten','label'=>'Vraag een meetafspraak aan']],
    ] : [];
    if ($fixture['slug'] === 'inmeetadvies') {
        $specs['browserCopy'] = [PlainText::class,['name'=>'SEO-titel'],'Twee ramen opmeten'];
        $specs['searchSnippet'] = [PlainText::class,['name'=>'Metabeschrijving'],'Zo meet je twee ramen voor zonwering.'];
    }
    if ($fixture['slug'] === 'materiaalnotities') {
        $blockType = $entries->getEntryTypeByHandle('novaMateriaalstap');
        if (!$blockType) {
            $blockType = new EntryType(['name'=>'Materiaalstap','handle'=>'novaMateriaalstap']);
            $blockLayout = $blockType->getFieldLayout();
            $blockTab = new FieldLayoutTab(['name'=>'Inhoud']);
            $blockTab->setLayout($blockLayout);
            $blockTab->setElements([new TitleField(),new CustomField($fields->getFieldByHandle('demoBody'))]);
            $blockLayout->setTabs([$blockTab]);
            $blockType->setFieldLayout($blockLayout);
            if (!$entries->saveEntryType($blockType)) { throw new RuntimeException(json_encode($blockType->getErrors())); }
        }
        $specs['materiaalstappen'] = [\craft\fields\Matrix::class,['name'=>'Materiaalstappen','entryTypes'=>[$blockType]],[
            'new1'=>['type'=>'novaMateriaalstap','title'=>'Controleer het licht','fields'=>['demoBody'=>'Bekijk het materiaal bij daglicht.']],
            'new2'=>['type'=>'novaMateriaalstap','title'=>'Vergelijk de afwerking','fields'=>['demoBody'=>'Leg de stalen naast elkaar.']],
        ]];
        if (!$blockType->getFieldLayout()->getFieldByHandle('adviceEmail')) {
            $tab = $blockType->getFieldLayout()->getTabs()[0];
            $tab->setElements([...$tab->getElements(),new CustomField($fields->getFieldByHandle('adviceEmail'))]);
            if (!$entries->saveEntryType($blockType)) { throw new RuntimeException(json_encode($blockType->getErrors())); }
        }
        if (!$blockType->getFieldLayout()->getFieldByHandle('adviceLink')) {
            $tab = $blockType->getFieldLayout()->getTabs()[0];
            $tab->setElements([...$tab->getElements(),new CustomField($fields->getFieldByHandle('adviceLink'))]);
            if (!$entries->saveEntryType($blockType)) { throw new RuntimeException(json_encode($blockType->getErrors())); }
        }
        if (!$blockType->getFieldLayout()->getFieldByHandle('controlepunten')) {
            $point = $entries->getEntryTypeByHandle('novaControlepunt');
            if (!$point) {
                $point = new EntryType(['name'=>'Controlepunt','handle'=>'novaControlepunt']);
                $layout = $point->getFieldLayout();
                $tab = new FieldLayoutTab(['name'=>'Inhoud']);
                $tab->setLayout($layout);
                $tab->setElements([new TitleField(),new CustomField($fields->getFieldByHandle('demoBody'))]);
                $layout->setTabs([$tab]);
                $point->setFieldLayout($layout);
                if (!$entries->saveEntryType($point)) { throw new RuntimeException(json_encode($point->getErrors())); }
            }
            $points = $fields->getFieldByHandle('controlepunten') ?? new \craft\fields\Matrix([
                'name'=>'Controlepunten','handle'=>'controlepunten','entryTypes'=>[$point],
            ]);
            if (!$points->id && !$fields->saveField($points)) { throw new RuntimeException(json_encode($points->getErrors())); }
            $tab = $blockType->getFieldLayout()->getTabs()[0];
            $tab->setElements([...$tab->getElements(),new CustomField($points)]);
            if (!$entries->saveEntryType($blockType)) { throw new RuntimeException(json_encode($blockType->getErrors())); }
        }
    }
    if ($fixture['slug'] === 'atelierprojecten' && Craft::$app->getPlugins()->isPluginEnabled('ckeditor')) {
        $specs['projectDetails'] = [\craft\ckeditor\Field::class,['name'=>'Projectdetails'],
            '<h2>Materialen en licht</h2><p>Combineer <strong>eikenhout</strong> met een lichte afwerking.</p><p><a href="/atelierprojecten/leeshoek">Bekijk de leeshoek</a></p>'];
    }
    $newSpecs = array_filter($specs,fn ($handle)=>!$type->id || !$type->getFieldLayout()->getFieldByHandle($handle),ARRAY_FILTER_USE_KEY);
    $exampleLink = ['type'=>'url','value'=>'http://localhost:18751/zonadvies/rolluiken','label'=>'Bekijk het advies',
        'target'=>'_blank','rel'=>'noopener','urlSuffix'=>'#advies'];
    if ($newHeadings || $addLink || $newSpecs || !$type->getFieldLayout()->getFirstElementByType(TitleField::class)) {
        $layout = $type->getFieldLayout();
        $tabs = $layout->getTabs();
        $tab = $tabs[0] ?? new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($layout);
        $elements = $tab->getElements();
        if (!$layout->getFirstElementByType(TitleField::class)) { array_unshift($elements, new TitleField()); }
        foreach (['bodyHeading'=>'Sectiekop', 'asideHeading'=>'Kop bij advies', 'serviceCopy' => 'Introductie', 'demoBody' => 'Hoofdtekst', 'editorNote' => 'Advies', 'seoTitle' => 'SEO title', 'metaDescription' => 'Meta description'] as $handle => $name) {
            if ($layout->getFieldByHandle($handle)) { continue; }
            $field = $fields->getFieldByHandle($handle) ?? new PlainText(['handle' => $handle, 'name' => $name]);
            if (!$field->id && !$fields->saveField($field)) {
                throw new RuntimeException(json_encode($field->getErrors()));
            }
            $elements[] = new CustomField($field);
        }
        foreach ($newSpecs as $handle=>[$class,$settings]) {
            $field = $fields->getFieldByHandle($handle) ?? new $class(['handle'=>$handle]+$settings);
            if (!$field->id && !$fields->saveField($field)) { throw new RuntimeException(json_encode($field->getErrors())); }
            $elements[] = new CustomField($field);
        }
        if ($addLink) {
            $link = $fields->getFieldByHandle('adviceLink') ?? new \craft\fields\Link(['handle'=>'adviceLink','name'=>'Advieslink',
                'types'=>['url'],'showLabelField'=>true,'advancedFields'=>['target','rel','urlSuffix']]);
            if (!$link->id && !$fields->saveField($link)) { throw new RuntimeException(json_encode($link->getErrors())); }
            $elements[] = new CustomField($link);
        }
        if ($fixture['slug'] === 'inmeetadvies' && !$layout->getFieldByHandle('upstairsHeading')) {
            $elements[] = new CustomField($fields->getFieldByHandle('bodyHeading'),['handle'=>'upstairsHeading','label'=>'Kop bovenverdieping']);
        }
        $tab->setElements($elements);
        $layout->setTabs($tabs ?: [$tab]);
        if (!$entries->saveEntryType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }
    }
    $section = $entries->getSectionByHandle($fixture['slug']);
    if (!$section) {
        $section = new Section(['name' => $fixture['title'], 'handle' => $fixture['slug'], 'type' => Section::TYPE_CHANNEL]);
        $section->setEntryTypes([$type]);
        $section->setSiteSettings([new Section_SiteSettings([
            'siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => $fixture['slug'] . '/{slug}',
            'template' => 'nova-demo/' . $fixture['slug'], 'enabledByDefault' => true,
        ])]);
        if (!$entries->saveSection($section)) {
            throw new RuntimeException(json_encode($section->getErrors()));
        }
    }
    foreach ($fixture['entries'] as $row) {
        $existing = Entry::find()->sectionId($section->id)->slug($row['slug'])->status(null)->one();
        if ($existing && trim($existing->title ?? '') === '') {
            $existing->title = $row['values'][0];
            if (!Craft::$app->getElements()->saveElement($existing)) {
                throw new RuntimeException(json_encode($existing->getErrors()));
            }
        }
        if ($existing) {
            if ($newSpecs) {
                foreach ($newSpecs as $handle=>$spec) { $existing->setFieldValue($handle,$spec[2]); }
                if (!Craft::$app->getElements()->saveElement($existing)) { throw new RuntimeException(json_encode($existing->getErrors())); }
            }
            if ($addLink) {
                $existing->setFieldValue('adviceLink',$exampleLink);
                if (!Craft::$app->getElements()->saveElement($existing)) { throw new RuntimeException(json_encode($existing->getErrors())); }
            }
            if ($newHeadings) {
                foreach ($fixture['headings'] as $handle => $value) {
                    $existing->setFieldValue($handle, $value);
                }
                if (!Craft::$app->getElements()->saveElement($existing)) { throw new RuntimeException(json_encode($existing->getErrors())); }
            }
            continue;
        }
        [$title, $intro, $body, $note] = $row['values'];
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $site->id, 'title' => $title, 'slug' => $row['slug']]);
        if ($withLink) { $entry->setFieldValue('adviceLink',$exampleLink); }
        foreach ($specs as $handle=>$spec) { $entry->setFieldValue($handle,$row[$handle] ?? $spec[2]); }
        $entry->setFieldValues(['serviceCopy' => $intro, 'demoBody' => $body, 'editorNote' => $note, 'seoTitle' => $title, 'metaDescription' => $intro] + $fixture['headings']);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException(json_encode($entry->getErrors()));
        }
    }
}

$material = Entry::find()->section('materiaalnotities')->slug('geolied-eiken')->one();
$step = $material->materiaalstappen->title('Vergelijk de afwerking')->one();
if ($step && !$step->adviceEmail) {
    $step->setFieldValue('adviceEmail','materiaal@example.test');
    if (!Craft::$app->getElements()->saveElement($step)) { throw new RuntimeException(json_encode($step->getErrors())); }
}
if ($step && !$step->adviceLink?->getUrl()) {
    $step->setFieldValue('adviceLink',['type'=>'url','value'=>'http://localhost:18751/zonadvies/rolluiken',
        'label'=>'Lees het montageadvies','urlSuffix'=>'#montage','target'=>'_blank','rel'=>'noopener']);
    if (!Craft::$app->getElements()->saveElement($step)) { throw new RuntimeException(json_encode($step->getErrors())); }
}
if ($step && !$step->controlepunten->status(null)->exists()) {
    $step->setFieldValue('controlepunten',[
        'new1'=>['type'=>'novaControlepunt','title'=>'Bekijk de nerf','fields'=>['demoBody'=>'Volg de lijnen van het eiken.']],
        'new2'=>['type'=>'novaControlepunt','title'=>'Voel het oppervlak','fields'=>['demoBody'=>'Controleer de randen van de staal.']],
    ]);
    if (!Craft::$app->getElements()->saveElement($step)) { throw new RuntimeException(json_encode($step->getErrors())); }
}

$categories = Craft::$app->getCategories();
$group = $categories->getGroupByHandle('demoThemas');
if (!$group) {
    $group = new CategoryGroup(['name' => 'Ontwerpthema’s', 'handle' => 'demoThemas', 'maxLevels' => 1]);
    $group->setSiteSettings([new CategoryGroup_SiteSettings([
        'siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'themas/{slug}', 'template' => 'nova-demo/thema',
    ])]);
    $related = $fields->getFieldByHandle('demoArtikelen') ?? new \craft\fields\Entries(['name' => 'Artikelen', 'handle' => 'demoArtikelen']);
    if (!$related->id && !$fields->saveField($related)) {
        throw new RuntimeException(json_encode($related->getErrors()));
    }
    $layout = $group->getFieldLayout();
    $tab = new FieldLayoutTab(['name' => 'Inhoud']);
    $tab->setLayout($layout);
    $tab->setElements([new TitleField(), new CustomField($related)]);
    $layout->setTabs([$tab]);
    $group->setFieldLayout($layout);
    if (!$categories->saveGroup($group)) {
        throw new RuntimeException(json_encode($group->getErrors()));
    }
}
foreach ([
    ['lichtregeling', 'Lichtregeling', ['zonadvies/screens', 'zonadvies/rolluiken', 'materiaalnotities/zonlicht']],
    ['houtafwerking', 'Houtafwerking', ['atelierprojecten/keuken-aan-de-tuin', 'atelierprojecten/leeshoek', 'materiaalnotities/geolied-eiken']],
] as [$slug, $title, $uris]) {
    if (Category::find()->groupId($group->id)->slug($slug)->status(null)->exists()) { continue; }
    $category = new Category(['groupId' => $group->id, 'siteId' => $site->id, 'slug' => $slug, 'title' => $title]);
    $category->setFieldValue('demoArtikelen', Entry::find()->siteId($site->id)->uri($uris)->ids());
    if (!Craft::$app->getElements()->saveElement($category)) {
        throw new RuntimeException(json_encode($category->getErrors()));
    }
}

$adviceType = $entries->getEntryTypeByHandle('novaZonadvies');
$relatedEntries = $fields->getFieldByHandle('demoArtikelen');
$themes = $fields->getFieldByHandle('adviesThemas') ?? new \craft\fields\Categories([
    'name'=>'Adviesonderwerpen','handle'=>'adviesThemas','source'=>'group:'.$group->uid,
]);
if (!$themes->id && !$fields->saveField($themes)) { throw new RuntimeException(json_encode($themes->getErrors())); }
$filesystems = Craft::$app->getFs();
if (!$filesystems->getFilesystemByHandle('novaDemoMedia')) {
    $fs = new \craft\fs\Local(['name'=>'Voorbeeldmedia','handle'=>'novaDemoMedia','path'=>'@webroot/nova-demo-assets',
        'hasUrls'=>true,'url'=>'@web/nova-demo-assets']);
    if (!$filesystems->saveFilesystem($fs)) { throw new RuntimeException(json_encode($fs->getErrors())); }
}
$volumes = Craft::$app->getVolumes();
$volume = $volumes->getVolumeByHandle('novaDemoMedia');
if (!$volume) {
    $volume = new \craft\models\Volume(['name'=>'Voorbeeldmedia','handle'=>'novaDemoMedia','fsHandle'=>'novaDemoMedia']);
    if (!$volumes->saveVolume($volume)) { throw new RuntimeException(json_encode($volume->getErrors())); }
}
$asset = \craft\elements\Asset::find()->volumeId($volume->id)->filename('screen-profiel.png')->one();
if (!$asset) {
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    $tmp = tempnam(sys_get_temp_dir(),'nova-screen-');
    try {
        $drawing = imagecreatetruecolor(320,160);
        imagefill($drawing,0,0,imagecolorallocate($drawing,248,249,249));
        $frame = imagecolorallocate($drawing,62,77,84);
        imagefilledrectangle($drawing,30,22,290,42,$frame);
        imagefilledrectangle($drawing,35,42,285,120,imagecolorallocate($drawing,161,177,166));
        imagefilledrectangle($drawing,30,120,290,125,$frame);
        imagestring($drawing,3,35,135,'Vooraanzicht van het screen',$frame);
        imagepng($drawing,$tmp);
        $asset = new \craft\elements\Asset(['tempFilePath'=>$tmp,'filename'=>'screen-profiel.png','newFolderId'=>$folder->id,
            'volumeId'=>$volume->id,'title'=>'Vooraanzicht van het screen','scenario'=>\craft\elements\Asset::SCENARIO_CREATE]);
        if (!Craft::$app->getElements()->saveElement($asset)) { throw new RuntimeException(json_encode($asset->getErrors())); }
    } finally { if (is_file($tmp)) { unlink($tmp); } }
}
$images = $fields->getFieldByHandle('adviesBeelden') ?? new \craft\fields\Assets(['name'=>'Adviesbeelden','handle'=>'adviesBeelden',
    'sources'=>['volume:'.$volume->uid],'defaultUploadLocationSource'=>'volume:'.$volume->uid]);
if (!$images->id && !$fields->saveField($images)) { throw new RuntimeException(json_encode($images->getErrors())); }
$layout = $adviceType->getFieldLayout();
$tab = $layout->getTabs()[0];
$newRelations = [];
foreach ([$relatedEntries,$themes,$images] as $relation) {
    if ($layout->getFieldByHandle($relation->handle)) { continue; }
    $tab->setElements([...$tab->getElements(),new CustomField($relation)]);
    $newRelations[] = $relation->handle;
}
if ($newRelations) {
    if (!$entries->saveEntryType($adviceType)) { throw new RuntimeException(json_encode($adviceType->getErrors())); }
    $relatedIds = [Entry::find()->uri('atelierprojecten/leeshoek')->one()->id,Entry::find()->uri('materiaalnotities/geolied-eiken')->one()->id];
    $themeIds = Category::find()->groupId($group->id)->slug('lichtregeling')->ids();
    foreach (Entry::find()->section('zonadvies')->slug(['screens','rolluiken'])->all() as $advice) {
        $advice->setFieldValues(array_intersect_key(['demoArtikelen'=>$relatedIds,'adviesThemas'=>$themeIds,'adviesBeelden'=>[$asset->id]],array_flip($newRelations)));
        if (!Craft::$app->getElements()->saveElement($advice)) { throw new RuntimeException(json_encode($advice->getErrors())); }
    }
}
$measurement = Entry::find()->section('inmeetadvies')->slug('twee-ramen')->one();
$measurementType = $measurement->getType();
$layout = $measurementType->getFieldLayout();
if (!$layout->getFieldByHandle('meetbeeld')) {
    $photo = $fields->getFieldByHandle('meetbeeld') ?? new \craft\fields\Assets(['name'=>'Meetbeeld','handle'=>'meetbeeld',
        'sources'=>['volume:'.$volume->uid],'defaultUploadLocationSource'=>'volume:'.$volume->uid,'maxRelations'=>1,
        'restrictFiles'=>true,'allowedKinds'=>['image']]);
    if (!$photo->id && !$fields->saveField($photo)) { throw new RuntimeException(json_encode($photo->getErrors())); }
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(),new CustomField($photo)]);
    if (!$entries->saveEntryType($measurementType)) { throw new RuntimeException(json_encode($measurementType->getErrors())); }
    $measurement->setFieldValue('meetbeeld',[$asset->id]);
    if (!Craft::$app->getElements()->saveElement($measurement)) { throw new RuntimeException(json_encode($measurement->getErrors())); }
}
if (!Entry::find()->sectionId($measurement->sectionId)->siteId($site->id)->slug('proefmeting')->drafts(null)->status(null)->exists()) {
    $draft = new Entry(['sectionId'=>$measurement->sectionId,'typeId'=>$measurement->typeId,'siteId'=>$site->id,
        'title'=>'Proefmeting in de werkplaats','slug'=>'proefmeting']);
    $draft->setFieldValues(['bodyHeading'=>'De proefopstelling','upstairsHeading'=>'Controle bij het bovenraam',
        'demoBody'=>'Controleer beide raamopeningen met de rolmaat.','browserCopy'=>'Proefmeting voorbereiden']);
    $editor = Craft::$app->getUsers()->getUserByUsernameOrEmail('editor');
    if (!Craft::$app->getDrafts()->saveElementAsDraft($draft,$editor->id,'Werkversie')) {
        throw new RuntimeException(json_encode($draft->getErrors()));
    }
}
if (Craft::$app->getPlugins()->isPluginEnabled('seomatic')) {
    $article = Entry::find()->section('inmeetadvies')->siteId($site->id)->slug('twee-ramen')->one();
    $bundles = \nystudio107\seomatic\Seomatic::$plugin->metaBundles;
    $bundle = $bundles->getContentMetaBundleForElement($article);
    $bundle->metaGlobalVars->seoTitle = '{{ entry.browserCopy ?: entry.seoTitle ?: entry.title }}';
    $bundle->metaGlobalVars->seoDescription = '{{ entry.searchSnippet ?: entry.metaDescription }}';
    $bundles->updateMetaBundle($bundle,$site->id);
}
// The standalone fixture script bypasses the end-of-request config flush.
Craft::$app->getProjectConfig()->flush();
