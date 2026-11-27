<?php

use InSpace\NovaCraft\LayoutRules;

require __DIR__ . '/../src/LayoutRules.php';
require __DIR__ . '/../src/RichText.php';
$dir = sys_get_temp_dir() . '/nova-rules-' . bin2hex(random_bytes(8));
$scope = ['en', 'service-example'];
$save = ['operation' => 'save', 'revision' => '0', 'purpose' => 'h1', 'instructions' => 'Use the page heading.', 'contentType' => 'service'];
$read = ['operation' => 'read', 'contentType' => 'service'];
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
try {
    $imageField = 'hero_image_url';
    $imageScope = ['en','image-example'];
    $imageRule = LayoutRules::handle($dir, $imageScope, $imageField, ['purpose'=>'image_url'] + $save, [$imageField=>true], [$imageField=>'url']);
    check(isset($imageRule['purposes'][$imageField]['link_url'], $imageRule['purposes'][$imageField]['image_url']), 'URL fields must offer link and image purposes.');
    $imageProjection = LayoutRules::handle($dir, $imageScope, $imageField, ['operation'=>'project','contentType'=>'service','name'=>'Image link'], [$imageField=>true], [$imageField=>'url']);
    $imageTemplate = $imageProjection['template'];
    $imageDestination = $imageTemplate['definition']['fields'][0];
    check($imageDestination['value_type'] === 'url' && $imageDestination['purpose'] === 'Image URL' &&
        $imageTemplate['mapping']['source_hints'] === [['field_id'=>$imageDestination['id'],'source_fields'=>['image_url']]], 'Image URL must use the primary image source.');
    $assetTypes = [$imageField=>'asset_url:fixture-volume'];
    $assetProjection = LayoutRules::handle($dir,$imageScope,$imageField,['operation'=>'project','contentType'=>'service','name'=>'Native image'],[$imageField=>true],$assetTypes);
    check($assetProjection['asset_volumes'] === [$imageField=>'fixture-volume'] &&
        $assetProjection['template']['definition']['fields'][0]['value_type'] === 'url' &&
        $assetProjection['template']['mapping']['source_hints'] === $imageTemplate['mapping']['source_hints'] &&
        !str_contains(json_encode($assetProjection['template']),'fixture-volume'), 'Asset volume identity belongs in the local write plan.');
    $initial = LayoutRules::handle($dir, $scope, 'heading', $save);
    check($initial['revision'] === 1, 'First save must create revision one.');
    check(LayoutRules::handle($dir, $scope, 'heading', $read) === $initial, 'Reload must preserve the saved rule.');
    check(LayoutRules::handle($dir, $scope, 'heading', ['revision' => '1'] + $save) === $initial, 'Unchanged saves must be idempotent.');
    check(LayoutRules::handle($dir, $scope, 'body', $save)['conflict'] === true, 'A stale field save must be refused.');
    $second = LayoutRules::handle($dir, $scope, 'body', ['revision' => '1', 'purpose' => 'content'] + $save);
    check($second['revision'] === 2, 'Distinct field changes must increment the revision.');
    check(LayoutRules::handle($dir, $scope, 'heading', $read)['rule'] === $initial['rule'], 'Editing one field must preserve its sibling.');
    check(LayoutRules::handle($dir, $scope, 'heading', ['contentType' => 'category'] + $read)['revision'] === 0, 'Content types must remain isolated.');
    check(LayoutRules::handle($dir, ['de','service-example'], 'heading', $read)['revision'] === 0, 'Native scopes must remain isolated.');
    $removed = LayoutRules::handle($dir, $scope, 'body', ['revision' => '2', 'purpose' => 'unmapped'] + $save);
    check($removed['rule'] === null && $removed['mappedFields'] === ['heading'], 'Unmapping must preserve other saved fields.');
    $available = array_fill_keys(['body', 'meta_title', 'meta_description'], true);
    $changes = ['body' => ['purpose' => 'intro'], 'meta_title' => ['purpose' => 'title','instructions'=>'Keep the town name.'], 'meta_description' => ['purpose' => 'meta_description']];
    $batch = ['operation' => 'saveLayout', 'contentType' => 'category', 'revision' => '0', 'changes' => json_encode($changes)];
    $result = LayoutRules::handle($dir, $scope, 'body', $batch, $available);
    check($result['revision'] === 1 && count($result['fields']) === 3, 'A layout must commit all changes in one revision.');
    check(isset($result['purposes']['body']['top_content']), 'Category fields must expose category roles.');
    $invalid = ['changes' => json_encode(['body' => ['purpose' => 'cta'], 'missing' => ['purpose' => 'custom']]), 'revision' => '1'] + $batch;
    try { LayoutRules::handle($dir, $scope, 'body', $invalid, $available); throw new RuntimeException('Invalid native field accepted.'); }
    catch (InvalidArgumentException $expected) {}
    $reloaded = LayoutRules::handle($dir, $scope, 'body', ['contentType' => 'category'] + $read, $available);
    check($reloaded === $result, 'A rejected batch must preserve every saved field.');
    $omitted = LayoutRules::handle($dir, $scope, 'body', ['changes' => '{"body":{"purpose":"omit"}}', 'revision'=>'1'] + $batch, $available);
    check($omitted['omittedFields'] === ['body'] && !in_array('body', $omitted['mappedFields'], true), 'Omission must be distinct from mapping.');
    check(LayoutRules::handle($dir, $scope, 'body', ['contentType'=>'category'] + $read, $available)['rule']['purpose'] === 'omit', 'Omission must survive reload.');
    check(!isset(LayoutRules::handle($dir, $scope, 'required', $read, ['required'=>false])['purposes']['required']['omit']), 'Required fields cannot be omitted.');
    $project = ['operation'=>'project', 'name'=>'Category landing', 'contentType'=>'category'];
    $projection = LayoutRules::handle($dir, $scope, 'body', $project, $available);
    check($projection['omissions'] === ['body'] && array_values($projection['targets']) === ['meta_description','meta_title'], 'Omissions must remain local in the frozen native write map.');
    $request = $projection['template'];
    check($request['definition']['version'] === 3 && $request['mapping']['source_hints'][1]['source_fields'] === ['title'], 'Expected V3 SEO source hint.');
    check($projection['targets'][$request['definition']['fields'][1]['id']] === 'meta_title', 'Delivery target must resolve to the exact native field.');
    try { LayoutRules::handle($dir, $scope, 'body', $project, ['body'=>true]); throw new RuntimeException('Missing target accepted.'); }
    catch (InvalidArgumentException $expected) {}
    $renamed = ['body'=>true,'search_title'=>true,'meta_description'=>true];
    $repair = ['revision'=>'2','changes'=>'{}','repairs'=>'{"meta_title":"search_title"}'] + $batch;
    try { LayoutRules::handle($dir,$scope,'body',$repair,$available); throw new RuntimeException('Removed a field that reappeared.'); }
    catch (InvalidArgumentException $expected) {}
    try { LayoutRules::handle($dir,$scope,'body',['repairs'=>'{"meta_title":"meta_description"}']+$repair,$renamed); throw new RuntimeException('Overwrote another rule.'); }
    catch (InvalidArgumentException $expected) {}
    $fixed = LayoutRules::handle($dir,$scope,'body',$repair,$renamed);
    check($fixed['revision'] === 3 && !isset($fixed['fields']['meta_title']) && $fixed['fields']['search_title'] === $result['fields']['meta_title'], 'Repair must move the original rule.');
    check(LayoutRules::handle($dir,$scope,'body',$repair,$renamed)['conflict'], 'A stale repair must not be applied.');
    $pruned = LayoutRules::handle($dir,$scope,'body',['revision'=>'3','repairs'=>'{"meta_description":""}']+$repair,['body'=>true,'search_title'=>true]);
    check($pruned['revision'] === 4 && array_keys($pruned['fields']) === ['body','search_title'], 'Explicit removal must preserve siblings.');
    $projection = LayoutRules::handle($dir,$scope,'body',$project,['body'=>true,'search_title'=>true]);
    check($projection['omissions'] === ['body'] && array_values($projection['targets']) === ['search_title'], 'Repaired layout should synchronize with the new handle.');
    $roleScope = ['role compatibility'];
    $inventory = ['title'=>false,'intro'=>true,'bodyHeading'=>true,'seoTitle'=>true,'meta_description'=>true];
    $menu = LayoutRules::handle($dir,$roleScope,'title',$read,$inventory);
    $richHeading = 'rich:projectDetails:h2:1';
    $richParagraph = 'rich:projectDetails:p:1';
    $articleMenu = LayoutRules::handle($dir,$roleScope,'projectDetails',$read,
        ['projectDetails'=>true,'embedded'=>true],['projectDetails'=>'rich_text','embedded'=>'formatted_example'])['purposes'];
    check(isset($articleMenu['projectDetails']['content']) && !isset($articleMenu['embedded']['content']),
        'Complete article mapping requires a captured formatted field.');
    $richInventory = array_fill_keys(array_keys(\InSpace\NovaCraft\RichText::fields('projectDetails',
        '<h2>Services</h2><h3>Local <em>projects</em></h3><p>Recent work</p>')),true);
    $richMenu = LayoutRules::handle($dir,$roleScope,$richHeading,['contentType'=>'category'] + $read,$richInventory)['purposes'];
    check(isset($richMenu[$richHeading]['h1'],$richMenu[$richHeading]['omit'],$richMenu[$richParagraph]['top_content'])
        && $richMenu['rich:projectDetails:run-h3:1'] === $richMenu[$richHeading]
        && !array_intersect(['intro','content','faq_answer','banner','top_content','bottom_content'],array_keys($richMenu[$richHeading])),
        'Formatted headings must offer inline purposes while adjacent paragraphs retain category body purposes.');
    LayoutRules::handle($dir,$roleScope,$richHeading,['purpose'=>'content','contentType'=>'category'] + $save,$richInventory);
    $legacyHeading = LayoutRules::handle($dir,$roleScope,$richHeading,$project,$richInventory);
    check($legacyHeading['template']['mapping']['source_hints'][0]['source_fields'] === ['content']
        && array_values($legacyHeading['targets']) === [$richHeading], 'Previously saved heading purposes must still synchronize.');
    $seo = LayoutRules::handle($dir,$roleScope,'title',$read,$inventory + ['browserCopy'=>true,'searchSnippet'=>true,'seoDescription'=>true],
        ['seoDescription'=>'assets'],false,['browserCopy'=>'SEO-titel','searchSnippet'=>'Meta description']);
    check($seo['seoSources'] === ['seoTitle'=>'title','meta_description'=>'meta_description','browserCopy'=>'title','searchSnippet'=>'meta_description'],
        'SEO suggestions must identify native text fields by handle or display name and skip incompatible field types.');
    check(array_keys($menu['purposes']['title']) === ['unmapped','h1','title','custom'], 'Native title menu differs.');
    check(!isset($menu['purposes']['seoTitle']['intro']) && isset($menu['purposes']['seoTitle']['title']), 'SEO title menu differs.');
    check(isset($menu['purposes']['bodyHeading']['cta']) && !isset($menu['purposes']['bodyHeading']['content']), 'Inline purposes differ.');
    check($menu['requiredFields'] === ['title'], 'Native required fields must be identified.');
    $rules = ['title'=>['purpose'=>'h1'],'intro'=>['purpose'=>'intro','required'=>true]];
    $write = ['contentType'=>'service','changes'=>json_encode($rules),'revision'=>'0'] + $batch;
    LayoutRules::handle($dir,$roleScope,'title',$write,$inventory);
    $request = ['contentType'=>'service'] + $project;
    $required = LayoutRules::handle($dir,$roleScope,'title',$request,$inventory)['template']['definition']['fields'];
    check(array_column($required,'required','label') === ['intro'=>true,'title'=>true], 'Supplied-value requirements must be projected.');
    $rules['intro']['required'] = false;
    LayoutRules::handle($dir,$roleScope,'intro',['revision'=>'1','changes'=>json_encode($rules)] + $write,$inventory);
    $optional = LayoutRules::handle($dir,$roleScope,'title',$request,$inventory)['template']['definition']['fields'];
    check(array_column($optional,'required','label') === ['intro'=>false,'title'=>true], 'Only optional fields can be relaxed.');
    // A layout from the older, unrestricted SEO menu still produces the same payload.
    $legacyScope = ['historical SEO layout'];
    LayoutRules::handle($dir,$legacyScope,'seoTitle',['purpose'=>'content']+$save,$inventory);
    $legacy = LayoutRules::handle($dir,$legacyScope,'seoTitle',$request,$inventory)['template'];
    check($legacy['definition']['fields'][0]['purpose'] === 'Rich text' && $legacy['mapping']['source_hints'][0]['source_fields'] === ['content'], 'Legacy SEO binding changed.');
    $context = fn ($request) => LayoutRules::handle($dir,['context-example'],'heading',$request + $read);
    $context($save);
    $project = ['operation'=>'project','name'=>'Context'];
    $batchContext = ['operation'=>'saveLayout','revision'=>'1','changes'=>'{}','templateInstructions'=>'Use Belgian Dutch.'];
    check($context($project)['template']['definition']['instructions'] === ['mode'=>'inherit','text'=>''], 'Legacy template instructions changed.');
    check($context($batchContext)['revision'] === 2, 'Context-only edit did not create a revision.');
    check($context($read)['templateInstructions'] === 'Use Belgian Dutch.', 'Saved instructions missing from editor.');
    check($context($project)['template']['definition']['instructions'] === ['mode'=>'set','text'=>'Use Belgian Dutch.'], 'Instructions missing from sync.');
    check($context($batchContext)['conflict'], 'Stale template context was accepted.');
    try {
        $context(['revision'=>'2','templateInstructions'=>str_repeat(chr(195).chr(169),4001)] + $batchContext);
        throw new LogicException('Oversize template instructions accepted.');
    } catch (InvalidArgumentException $expected) {}
    check($context(['revision'=>'2','templateInstructions'=>''] + $batchContext)['revision'] === 3, 'Clearing template instructions failed.');
    check($context($project)['template']['definition']['instructions']['mode'] === 'inherit', 'Cleared context still synchronized.');
    $sourceA = ['local-design','example-a'];
    $sourceB = ['local-design','example-b'];
    $design = fn ($source,$input) => LayoutRules::handle($dir,$source,'heading',$input,null,shareDesign:true);
    check($design($sourceA,$save)['revision'] === 1,'First destination revision missing.');
    $secondExample = $design($sourceB,$read);
    check($secondExample['differentExample'] && $secondExample['rule']['purpose'] === 'h1','Second example lost the destination rules.');
    try { $design($sourceB,['revision'=>'1']+$save); throw new LogicException('Example replaced without confirmation.'); }
    catch (InvalidArgumentException $expected) {}
    $confirmed = $design($sourceB,['revision'=>'1','replaceExample'=>'1']+$save);
    check(!$confirmed['differentExample'] && $confirmed['revision'] === 2,'Example replacement did not advance the shared revision.');
    check($design($sourceA,['revision'=>'1']+$save)['conflict'] === true,'Stale example overwrote replacement.');
    check($design(['other-design','example-a'],$read)['revision'] === 0,'Rules leaked to another destination.');
    check($design($scope,$read)['revision'] === LayoutRules::handle($dir,$scope,'heading',$read)['revision'],'Legacy example history lost.');
    echo "Layout revision, missing-field repair and projection checks passed\n";
} finally {
    foreach (glob($dir . '/*') as $scopeDirectory) {
        foreach (glob($scopeDirectory . '/*') as $file) { unlink($file); }
        rmdir($scopeDirectory);
    }
    rmdir($dir);
}
