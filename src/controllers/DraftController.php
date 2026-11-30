<?php

namespace InSpace\NovaCraft\controllers;

use Craft;
use craft\elements\Entry;
use InSpace\NovaCraft\NativeField;
use InSpace\NovaCraft\TemplateSync;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\Response;

final class DraftController extends Controller
{
    public function actionExamples(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('accessPlugin-nova');
        $request = Craft::$app->getRequest();
        $term = $request->getRequiredBodyParam('query');
        if (!is_string($term) || trim($term) === '' || mb_strlen($term) > 200) {
            throw new BadRequestHttpException('Enter a title or page path of up to 200 characters.');
        }
        $plugin = \InSpace\NovaCraft\Plugin::getInstance();
        $query = $plugin->exampleQuery((int)$request->getRequiredBodyParam('siteId'))->sectionId((int)$request->getRequiredBodyParam('sectionId'))
            ->typeId((int)$request->getRequiredBodyParam('typeId'))
            ->andWhere(['or',['like','elements_sites.title',trim($term)],['like','elements_sites.uri',trim($term)]])
            ->orderBy(['elements.id'=>SORT_DESC])->limit(51);
        $results = $plugin->exampleOptions($query->all(),true);
        return $this->asJson(['entries'=>array_slice($results,0,50),'more'=>count($results)>50]);
    }

    public function actionExamplePreview(): Response
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-nova');
        $request = Craft::$app->getRequest();
        $entry = \InSpace\NovaCraft\Plugin::getInstance()->exampleQuery((int)$request->getRequiredQueryParam('siteId'))
            ->id((int)$request->getRequiredQueryParam('entryId'))->one();
        $user = Craft::$app->getUser()->getIdentity();
        if (!$entry || !$entry->sectionId || (method_exists($entry,'canView') && !$entry->canView($user)) || !\InSpace\NovaCraft\DraftWriter::canSaveDraft($entry,$user) || !($url = $entry->getUrl())) {
            throw new \yii\web\ForbiddenHttpException();
        }
        if ($entry->getIsDraft() || $entry->getStatus() !== 'live') {
            $base = rtrim(\craft\helpers\UrlHelper::siteUrl(siteId:$entry->siteId),'/');
            if ($url !== $base && !str_starts_with($url,$base.'/')) {
                throw new BadRequestHttpException('This private example requires a preview URL on its Craft site.');
            }
            $token = Craft::$app->getTokens()->createPreviewToken(['preview/preview',[
                'elementType'=>Entry::class,'canonicalId'=>$entry->getCanonicalId(),'siteId'=>$entry->siteId,'draftId'=>$entry->draftId,
            ]]);
            if (!$token) { throw new \yii\web\ServerErrorHttpException('Could not create a Craft preview.'); }
            $url = \craft\helpers\UrlHelper::urlWithToken($url,$token);
        }
        $response = $this->redirect($url);
        $response->setNoCacheHeaders();
        $response->getHeaders()->set('Referrer-Policy','no-referrer');
        return $response;
    }

    private function editableField(): array
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('accessPlugin-nova');
        $request = Craft::$app->getRequest();
        $entry = \InSpace\NovaCraft\Plugin::getInstance()->exampleQuery((int)$request->getRequiredBodyParam('siteId'))
            ->id($request->getRequiredBodyParam('entryId'))->one();
        $user = Craft::$app->getUser()->getIdentity();
        if (!$entry || !\InSpace\NovaCraft\DraftWriter::canSaveDraft($entry,$user) || !$entry->sectionId) {
            throw new BadRequestHttpException('Choose an editable entry.');
        }
        $handle = (string)$request->getBodyParam('field','');
        return [$entry, $handle];
    }

    public function actionConnection(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAdmin(false);
        try {
            $input = Craft::$app->getRequest()->getBodyParams();
            unset($input['posting_user_id']);
            if (($input['operation'] ?? '') === 'save' && array_key_exists('posting_username',$input)) {
                if (!is_string($input['posting_username'])) { throw new \InvalidArgumentException('Enter a Craft username.'); }
                $name = trim($input['posting_username']);
                $actor = $name === '' ? null : Craft::$app->getUsers()->getUserByUsernameOrEmail($name);
                if ($name !== '' && (!$actor || $actor->getStatus() !== 'active')) { throw new \InvalidArgumentException('Choose an active Craft user.'); }
                $input['posting_user_id'] = (string)$actor?->id;
                $input['posting_username'] = (string)$actor?->username;
            }
            $result = \InSpace\NovaCraft\Connection::handle(Craft::$app->getPath()->getStoragePath().'/nova-private',
                Craft::$app->getConfig()->getGeneral()->securityKey, $input);
            if ($result['resume_discovery'] && !\InSpace\NovaCraft\ReadyWake::runAfterResponse(CRAFT_BASE_PATH,dirname(__DIR__,2).'/bin/inspect-deliveries.php')) {
                throw new \RuntimeException('Delivery check pending. Check the PHP CLI executable, worker script and web PHP process functions.');
            }
            return $this->asJson($result);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Craft::$app->getResponse()->setStatusCode(422);
            return $this->asJson(['error'=>$e->getMessage()]);
        }
    }

    public function actionRule(): Response
    {
        [$entry, $handle] = $this->editableField();
        $this->requireAdmin(false);
        $directory = Craft::$app->getPath()->getStoragePath().'/nova-private';
        $key = Craft::$app->getConfig()->getGeneral()->securityKey;
        $scope = [$entry->siteId, $entry->sectionId, $entry->typeId, $entry->id];
        $available = $entry->getType()->hasTitleField ? ['title'=>false] : [];
        $valueTypes = [];
        $imageDestinations = [];
        $hyperLabels = [];
        $labels = ['title'=>'Entry title'];
        foreach (\InSpace\NovaCraft\Plugin::layoutFields($entry->getFieldLayout()) as $field) {
            if ($field instanceof \verbb\hyper\fields\HyperField) {
                if (\InSpace\NovaCraft\HyperLink::available($entry,$field)) {
                    $handleKey = $field->handle;
                    $available[$handleKey] = !NativeField::layoutElement($entry,$field)->required && !$field->minLinks;
                    $available['label:'.$handleKey] = true;
                    $hyperLabels[$handleKey] = $labels[$handleKey] = $field->name;
                    $hyperLabels['label:'.$handleKey] = $labels['label:'.$handleKey] = $field->name.' · Link text';
                    $valueTypes[$handleKey] = 'url';
                }
                continue;
            }
            if ($field instanceof \craft\fields\Link && $field->showLabelField) {
                $available['label:'.$field->handle] = true;
                $labels['label:'.$field->handle] = $field->name.' · Link text';
            }
            if (NativeField::isRelation($field)) {
                $available[$field->handle] = NativeField::optionalRelation($entry,$field);
                $labels[$field->handle] = $field->name;
                $valueTypes[$field->handle] = $field instanceof \craft\fields\Assets ? 'assets' : 'relation';
                if ($volumeUid = NativeField::imageVolume($field)) {
                    $valueTypes[$field->handle] = 'asset_url:'.$volumeUid;
                    $volume = Craft::$app->getVolumes()->getVolumeByUid($volumeUid);
                    $site = $field->targetSiteId ? Craft::$app->getSites()->getSiteByUid($field->targetSiteId) : $entry->getSite();
                    if ($volume && $site) { $imageDestinations[$field->handle] = ['volume'=>$volume->name,'site'=>$site->name]; }
                }
            } elseif ($type = NativeField::valueType($field)) {
                $labels[$field->handle] = $field->name;
                $valueTypes[$field->handle] = $type;
                $element = NativeField::layoutElement($entry,$field);
                $available[$field->handle] = !($element?->required ?? true);
            }
        }
        try {
            $input = Craft::$app->getRequest()->getBodyParams();
            $sync = ($input['operation'] ?? '') === 'sync';
            $needsDesign = $sync || array_filter(\InSpace\NovaCraft\Plugin::layoutFields($entry->getFieldLayout()),
                static fn($field) => $field instanceof \craft\fields\Matrix || in_array($field::class,NativeField::RICH_TEXT_TYPES,true));
            $capture = $needsDesign ? \InSpace\NovaCraft\DraftWriter::captureExample($entry) : null;
            $richFields = $capture['fields'] ?? ($needsDesign ? \InSpace\NovaCraft\DraftWriter::captureRichFields($entry) : []);
            $matrix = [];
            foreach (\InSpace\NovaCraft\Plugin::layoutFields($entry->getFieldLayout()) as $field) {
                if (!$field instanceof \craft\fields\Matrix) { continue; }
                $matrix = \InSpace\NovaCraft\MatrixTargets::fields($capture ?? [],layout:$entry->getFieldLayout());
                break;
            }
            $matrixTypes = [];
            foreach ($matrix as $target=>$info) {
                $available[$target] = $info['optional'];
                $valueTypes[$target] = $matrixTypes[$target] = $info['type'] ?? 'text';
            }
            $rich = $richLabels = $richLinkLabels = [];
            foreach (\InSpace\NovaCraft\Plugin::layoutFields($entry->getFieldLayout()) as $field) {
                if (!in_array($field::class,NativeField::RICH_TEXT_TYPES,true)) { continue; }
                $html = $richFields[$field->handle]['value'] ?? '';
                if (!isset($richFields[$field->handle])) { $valueTypes[$field->handle] = 'formatted_example'; }
                foreach (\InSpace\NovaCraft\RichText::fields($field->handle,$html) as $target=>$item) {
                    if (isset($item['labelField'])) { $richLinkLabels[$target] = $item['labelField']; }
                    $available[$target] = true;
                    $valueTypes[$target] = $matrixTypes[$target] = in_array($item['tag'],['href','src'],true) ? 'url' : 'text';
                    $rich[$target] = match ($item['tag']) {
                        'alt' => ['alt'=>$item['text'],'src'=>$item['previewSrc']],
                        'src' => ['alt'=>$item['alt'],'src'=>$item['previewSrc']],
                        default => $item['text'],
                    };
                    $labels[$target] = $field->name.' · '.(match ($item['tag']) { 'href'=>'Link URL','src'=>'Image URL','alt'=>'Image description','run-p'=>'Paragraph text',default=>str_starts_with($item['tag'],'run-') ? strtoupper(substr($item['tag'],4)).' text' : strtoupper($item['tag']) }).' '.$item['number'];
                    $displayLabel = in_array($item['tag'],['a','run-a'],true) ? $field->name.' · Link text '.$item['number'] : $labels[$target];
                    $richLabels[$target] = $displayLabel.' · '.mb_strimwidth($item['tag'] === 'src' ? $item['previewSrc'] : $item['text'],0,64,'…');
                }
            }
            if (!isset($available[$handle]) && ($input['operation'] ?? '') === 'read') { $handle = array_key_first($available); }
            if (!isset($available[$handle])) { throw new \InvalidArgumentException('Choose a supported field on this entry.'); }
            $route = TemplateSync::sectionRoute($entry,$capture);
            $matrixLabels = array_map(static fn ($field)=>$field['label'],$matrix);
            $request = $sync ? ['operation'=>'project','name'=>$entry->title]+$input : $input;
            $layout = \InSpace\NovaCraft\Connection::layout($directory,$key,$scope,$handle,$request,$available,$valueTypes,$labels+$matrixLabels);
            if ($sync) {
                $projection = $layout;
                foreach ($projection['targets'] as $target) {
                    if (preg_match('/^rich:([^:]+):alt:([0-9]+)$/D',$target,$match)
                        && in_array("rich:$match[1]:src:$match[2]",$projection['omissions'],true)) {
                        throw new \InvalidArgumentException('Keep the formatted image to map its description.');
                    }
                    if (isset($richLinkLabels[$target]) && in_array($richLinkLabels[$target],$projection['omissions'],true)) {
                        throw new \InvalidArgumentException('Keep the formatted link text to map its destination, or omit the whole link.');
                    }
                }
                foreach ($projection['template']['definition']['fields'] as $index=>$destination) {
                    $target = $projection['targets'][$destination['id']];
                    $limit = isset($matrix[$target]) ? ($matrix[$target]['characterLimit'] ?? null)
                        : NativeField::characterLimit($entry->getFieldLayout()->getFieldByHandle($target));
                    if ($limit !== null) {
                        $projection['template']['definition']['fields'][$index]['constraints'] = ['max_length'=>$limit];
                    }
                }
                if (isset($input['syncPrefix'])) {
                    if (!$route || $route['path_prefix'] !== $input['syncPrefix']) { throw new \RuntimeException('The section URL changed. Reload the layout before synchronizing.'); }
                    $projection['route'] = $route;
                }
                if ((string)$projection['revision'] !== ($input['revision'] ?? null)) { throw new \RuntimeException('Reload the newer saved layout.'); }
                \InSpace\NovaCraft\DraftWriter::checkSyncDesign($entry,$capture);
                if ($capture === null && ($entry->getIsDraft() || $entry->getStatus() !== 'live')) {
                    throw new \RuntimeException('This design needs a live example because Craft must duplicate its native fields during delivery.');
                }
                if ($capture !== null) { $projection['example'] = $capture; }
                foreach (array_unique(array_merge(array_values($projection['targets']),$projection['omissions'])) as $target) {
                    if (str_starts_with($target,'label:')) { $target = substr($target,6); }
                    if (str_starts_with($target,'rich:')) { $target = explode(':',$target)[1]; }
                    if (str_starts_with($target,'matrix:')) { $target = explode(':',$target)[1]; }
                    if ($target !== 'title') {
                        $projection['instances'][$target] = NativeField::instanceId($entry,$entry->getFieldLayout()->getFieldByHandle($target));
                        if ($capture === null && isset($richFields[$target])) {
                            $projection['example']['nativeDuplicate'] = true;
                            $projection['example']['fields'][$target] = $richFields[$target];
                        }
                    }
                }
                return $this->asJson(\InSpace\NovaCraft\Connection::syncLayout($directory,$key,$scope,$projection) + ['exampleCaptured'=>$capture !== null]);
            }
            if (!empty($layout['conflict']) || !empty($layout['ownerChanged'])) { return $this->asJson($layout); }
            $samples = [];
            foreach (array_keys($available) as $handle) {
                if (isset($rich[$handle])) { $samples[$handle] = $rich[$handle]; continue; }
                if (str_starts_with($handle,'label:')) {
                    if (isset($matrix[$handle])) {
                        if ($sample = $matrix[$handle]['sample']) { $samples[$handle] = $sample; }
                        continue;
                    }
                    $link = $entry->getFieldValue(substr($handle,6));
                    if ($link && $link->getUrl()) {
                        $label = $link instanceof \verbb\hyper\models\LinkCollection ? $link->getText() : $link->getLabel();
                        $samples[$handle] = ['url'=>$link->getUrl(),'text'=>$label ?: $link->getUrl()];
                    }
                    continue;
                }
                $value = isset($matrix[$handle]) ? $matrix[$handle]['sample'] : ($handle === 'title' ? $entry->title : $entry->getFieldValue($handle));
                if (NativeField::isRelation($entry->getFieldLayout()->getFieldByHandle($handle))) {
                    foreach ($value->all() as $related) {
                        if (NativeField::canView($related,Craft::$app->getUser()->getIdentity()) && $related->getUrl()) {
                            $samples[$handle][] = ['url'=>$related->getUrl(),'title'=>$related->title]
                                + ($related instanceof \craft\elements\Asset ? ['asset'=>true] : []);
                        }
                    }
                    continue;
                }
                if (in_array($valueTypes[$handle] ?? '',['rich_text','formatted_example'],true)) {
                    $text = strip_tags($richFields[$handle]['value'] ?? '');
                    if ($text !== '') { $samples[$handle] = ['formattedText'=>html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8')]; }
                    continue;
                }
                if ($value instanceof \craft\fields\data\LinkData || $value instanceof \verbb\hyper\models\LinkCollection) { $value = $value->getUrl(); }
                if (is_string($value) && $value !== '') { $samples[$handle] = $value; }
            }
            $sections = NativeField::sectionSeoSources($entry);
            $overrides = NativeField::customSeoSources($entry);
            return $this->asJson($layout + ['previewValues'=>$samples,'customSeoSources'=>$overrides,'sectionSeoSources'=>$sections,
                'initialSeoMappings'=>NativeField::initialSeoMappings($layout['seoSources'],$sections,$overrides),'imageDestinations'=>$imageDestinations,
                'matrixLabels'=>$matrixLabels+$richLabels+$hyperLabels,'matrixTypes'=>$matrixTypes+array_intersect_key($valueTypes,$hyperLabels),'sectionPrefix'=>$route['path_prefix'] ?? null]);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            Craft::$app->getResponse()->setStatusCode(422);
            return $this->asJson(['error'=>$error->getMessage()]);
        }
    }
}
