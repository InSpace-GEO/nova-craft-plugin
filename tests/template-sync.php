<?php
require __DIR__.'/../src/NativeField.php';
use InSpace\NovaCraft\Connection;
use InSpace\NovaCraft\DeliveryPlan;
require __DIR__."/../src/DeliveryPlan.php";
use InSpace\NovaCraft\LayoutRules;
require __DIR__.'/../src/Connection.php';
require __DIR__.'/../src/LayoutRules.php';
require __DIR__.'/../src/TemplateSync.php';

$dir = sys_get_temp_dir().'/nova-sync-'.bin2hex(random_bytes(10));
mkdir($dir, 0700);
$file = "$dir/service.json";
$other = '00000000-0000-4000-8000-000000000003';
$route = ['page_type'=>'service','path_prefix'=>'/existing/','template_id'=>$other];
file_put_contents($file,json_encode(['settings'=>['revision'=>3,'defaults'=>['informative'=>$other],'routes'=>[$route]],'template'=>null]));
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener,false);
fclose($listener);
$server = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/template-service.php'],[1=>['file',"$dir/http.log",'a'],2=>['file',"$dir/http.log",'a']],$pipes,null,['NOVA_TEST_TEMPLATE_STATE'=>$file]);
function checked(bool $condition): void { if (!$condition) { throw new RuntimeException('Template synchronization regression'); } }
try {
    for ($i=0;$i<100;$i++) {
        $socket = @stream_socket_client('tcp://'.$address,$errno,$message,0.1);
        if ($socket) { fclose($socket); break; }
        usleep(20000);
    }
    $scope = ['demo','service'];
    $key = random_bytes(32);
    $credentials = ['operation'=>'save','base_url'=>'http://'.$address,'site_id'=>'00000000-0000-4000-8000-000000000001','token'=>'fixture'];
    Connection::handle($dir,$key,$credentials);
    $rules = ['contentType'=>'service','operation'=>'save','revision'=>'0','purpose'=>'intro'];
    LayoutRules::handle("$dir/layouts",$scope,'intro',$rules);
    $project = ['operation'=>'project','name'=>'Example service'] + $rules;
    $projection = LayoutRules::handle("$dir/layouts",$scope,'intro',$project);
    $sync = fn ($value) => Connection::syncLayout($dir,$key,$scope,$value);
    $design = ['destination','demo'];
    $projection += ['design'=>$design,'source'=>$scope];
    $first = $sync($projection);
    checked($first['template_revision'] === 1 && $first === $sync($projection));
    $state = json_decode(file_get_contents($file),true);
    checked($state['settings'] === ['defaults'=>['informative'=>$other,'service'=>$first['template_id']],'routes'=>[$route],'revision'=>4]);
    LayoutRules::handle("$dir/layouts",$scope,'intro',['revision'=>'1','operation'=>'saveLayout','templateInstructions'=>'Use Belgian Dutch.',
        'changes'=>json_encode(['intro'=>['purpose'=>'intro','required'=>true,'instructions'=>'Use the local service name.']])]+$rules);
    $updated = LayoutRules::handle("$dir/layouts",$scope,'intro',$project);
    $updated['template']['definition']['fields'][0]['constraints'] = ['max_length'=>4];
    $updated += ['design'=>$design,'source'=>$scope];
    checked($sync($updated)['template_revision'] === 2);
    $remote = json_decode(file_get_contents($file),true)['template']['definition'];
    checked($remote['instructions'] === ['mode'=>'set','text'=>'Use Belgian Dutch.']);
    checked($remote['fields'][0]['instructions'] === 'Use the local service name.');
    try { $sync($projection); throw new LogicException('Older layout overwrote a newer synchronized layout'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'newer local layout')); }
    $field = $projection['template']['definition']['fields'][0];
    $delivery = ['site_id'=>$credentials['site_id'],'configuration'=>['id'=>$first['template_id'],'revision'=>1,
        'name'=>'Example service','page_type'=>'service','fields'=>[array_intersect_key($field,array_flip(['id','label','required','value_type']))],'groups'=>[]],
        'content'=>[$field['id']=>'0']];
    $resolve = fn ($snapshot) => DeliveryPlan::resolve($dir,$credentials['base_url'],$credentials['site_id'],$snapshot);
    checked($resolve($delivery)['values'] === ['intro'=>'0']);
    checked($resolve(['content'=>[]]+$delivery)['values'] === []);
    checked($resolve(['content'=>[$field['id']=>'']]+$delivery)['values'] === ['intro'=>'']);
    try { $resolve(['content'=>['unexpected'=>'value']]+$delivery); throw new LogicException('Unknown destination accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'unknown native')); }
    $strict = $delivery;
    $strict['configuration']['revision'] = 2;
    $strict['configuration']['fields'][0]['required'] = true;
    $strict['configuration']['fields'][0]['constraints'] = ['max_length'=>4];
    $utf = str_repeat('é',4);
    checked($resolve(['content'=>[$field['id']=>$utf]]+$strict)['values'] === ['intro'=>$utf]);
    try { $resolve(['content'=>[$field['id']=>$utf.'x']]+$strict); throw new LogicException('Oversized text accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'4-character limit')); }
    checked($resolve($strict)['values'] === ['intro'=>'0']);
    try { $resolve(['content'=>[]]+$strict); throw new LogicException('Omitted required input was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'A required delivery value is missing for "intro" in template revision 2.'); }
    $incomplete = $strict;
    $incomplete['configuration']['fields'] = [];
    try { $resolve($incomplete); throw new LogicException('Incomplete configuration was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'The delivery configuration is missing field "intro" from template revision 2.'); }
    $changed = $strict;
    $changed['configuration']['fields'][0]['label'] = 'Incoming label';
    try { $resolve($changed); throw new LogicException('Changed field label was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'Field "intro" differs from template revision 2 (setting "label").'); }
    require_once __DIR__.'/../src/DeliveryPage.php';
    $item = ['id'=>'00000000-0000-4000-8000-000000000010','content_item_version_id'=>'1','source_sha256'=>str_repeat('a',64),'created_at'=>'2026-01-01T00:00:00Z'];
    \InSpace\NovaCraft\DeliveryWorker::run($dir,$credentials['base_url'],$credentials['site_id'],
        fn ()=>json_encode(['items'=>[$item],'next_cursor'=>'1']),fn ()=>$resolve($changed));
    $failure = Connection::handle($dir,$key,[])['failed_deliveries'][0];
    checked($failure['id'] === $item['id'] && $failure['error'] === 'Field "intro" differs from template revision 2 (setting "label").');
    checked(count(glob("$dir/templates/*/".$first['template_id']."-*.json")) === 2);
    $link = 'adviceLink';
    $available = ['intro'=>true,$link=>true];
    LayoutRules::handle("$dir/layouts",$scope,$link,['revision'=>'2','purpose'=>'link_url']+$rules,$available,[$link=>'url']);
    $available['adviceEmail'] = true;
    $types = [$link=>'url','adviceEmail'=>'email'];
    LayoutRules::handle("$dir/layouts",$scope,'adviceEmail',['revision'=>'3','purpose'=>'email']+$rules,$available,$types);
    $caption = 'label:'.$link;
    $available[$caption] = true;
    LayoutRules::handle("$dir/layouts",$scope,$caption,['revision'=>'4','purpose'=>'button_text']+$rules,$available,$types);
    $available['adviesThemas'] = true;
    $types['adviesThemas'] = 'relation';
    try {
        LayoutRules::handle("$dir/layouts",$scope,'adviesThemas',['revision'=>'5','purpose'=>'omit']+$rules,['adviesThemas'=>false]+$available,$types);
        throw new LogicException('Accepted omission of a required relationship.');
    } catch (InvalidArgumentException $e) { checked(str_contains($e->getMessage(),'purpose')); }
    LayoutRules::handle("$dir/layouts",$scope,'adviesThemas',['revision'=>'5','purpose'=>'omit']+$rules,$available,$types);
    $available['adviesBeelden'] = true;
    $types['adviesBeelden'] = 'assets';
    try {
        LayoutRules::handle("$dir/layouts",$scope,'adviesBeelden',['revision'=>'6','purpose'=>'omit']+$rules,['adviesBeelden'=>false]+$available,$types);
        throw new LogicException('Accepted omission of a required Assets field.');
    } catch (InvalidArgumentException $e) { checked(str_contains($e->getMessage(),'purpose')); }
    LayoutRules::handle("$dir/layouts",$scope,'adviesBeelden',['revision'=>'6','purpose'=>'omit']+$rules,$available,$types);
    $urlProjection = LayoutRules::handle("$dir/layouts",$scope,$link,$project,$available,$types);
    $urlProjection += ['design'=>$design,'source'=>$scope];
    $latest = $sync($urlProjection);
    checked(in_array('adviesBeelden',$urlProjection['omissions'],true) && !in_array('adviesBeelden',$urlProjection['targets'],true));
    checked(in_array('adviesThemas',$urlProjection['omissions'],true) && !in_array('adviesThemas',$urlProjection['targets'],true));
    $config = $delivery['configuration'];
    $config['revision'] = $latest['template_revision'];
    $config['fields'] = $urlProjection['template']['definition']['fields'];
    $urlId = array_search($link,$urlProjection['targets'],true);
    checked(array_column($config['fields'],'value_type','id')[$urlId] === 'url');
    $urlDelivery = ['configuration'=>$config,'content'=>$delivery['content']+[$urlId=>'https://example.org/test']]+$delivery;
    checked($resolve($urlDelivery)['values'][$link] === 'https://example.org/test');
    checked($resolve($urlDelivery)['url_fields'] === [$link]);
    $captionId = array_search($caption,$urlProjection['targets'],true);
    checked(array_column($config['fields'],'value_type','id')[$captionId] === 'text');
    $urlDelivery['content'][$captionId] = 'Meer informatie';
    checked($resolve($urlDelivery)['values'][$caption] === 'Meer informatie');
    $emailId = array_search('adviceEmail',$urlProjection['targets'],true);
    checked(array_column($config['fields'],'value_type','id')[$emailId] === 'email');
    $urlDelivery['content'][$emailId] = 'sales@example.test';
    checked($resolve($urlDelivery)['email_fields'] === ['adviceEmail']);
    try { $resolve(['content'=>[$emailId=>'not an address']+$urlDelivery['content']]+$urlDelivery); throw new LogicException('Malformed email accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'Invalid value')); }
    $urlDelivery['content'][$urlId] = 'javascript:void(0)';
    try { $resolve($urlDelivery); throw new LogicException('Unsafe URL accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === sprintf('Invalid value for "%s" in template revision %d. Expected url.',$link,$latest['template_revision'])); }
    $replacement = ['demo','second-example'];
    $newProjection = ['source'=>$replacement,'revision'=>$urlProjection['revision']+1]+$urlProjection;
    $newDefault = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($newDefault['template_id'] === $latest['template_id'] && $newDefault['template_revision'] === $latest['template_revision']+1);
    checked($resolve($delivery)['scope'] === $scope);
    $urlDelivery['configuration']['revision'] = $newDefault['template_revision'];
    $urlDelivery['content'][$urlId] = 'https://example.org/test';
    checked($resolve($urlDelivery)['scope'] === $replacement);
    $newProjection['example'] = ['content'=>'First private example'];
    $captured = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($captured['template_revision'] === $newDefault['template_revision'] + 1);
    $urlDelivery['configuration']['revision'] = $captured['template_revision'];
    $newProjection['example']['content'] = 'Changed private example';
    $changed = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($changed['template_revision'] === $captured['template_revision'] + 1);
    checked($changed === Connection::syncLayout($dir,$key,$replacement,$newProjection));
    checked($resolve($urlDelivery)['example']['content'] === 'First private example');
    $urlDelivery['configuration']['revision'] = $changed['template_revision'];
    checked($resolve($urlDelivery)['example']['content'] === 'Changed private example');
    checked(!str_contains(file_get_contents($file),'private example'));
    unset($newProjection['example']);
    $newProjection['instances'] = [$link=>'previous-instance'];
    $bound = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    $urlDelivery['configuration']['revision'] = $bound['template_revision'];
    $newProjection['instances'][$link] = 'replacement-instance';
    $rebound = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($rebound['template_revision'] === $bound['template_revision']+1 && $resolve($urlDelivery)['instances'][$link] === 'previous-instance');
    $urlDelivery['configuration']['revision'] = $rebound['template_revision'];
    checked($resolve($urlDelivery)['instances'][$link] === 'replacement-instance' && !str_contains(file_get_contents($file),'replacement-instance'));
    $named = LayoutRules::handle("$dir/layouts",$scope,$link,$project,$available,$types,false,[$link=>'Consultation link']);
    checked($named['targets'] === $newProjection['targets']);
    $newProjection['template'] = $named['template'];
    $renamed = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($renamed['template_revision'] === $rebound['template_revision']+1);
    checked($renamed === Connection::syncLayout($dir,$key,$replacement,$newProjection));
    checked($resolve($urlDelivery)['values'][$link] === 'https://example.org/test');
    $urlDelivery['configuration']['revision'] = $renamed['template_revision'];
    $urlDelivery['configuration']['fields'] = $named['template']['definition']['fields'];
    checked($resolve($urlDelivery)['values'][$link] === 'https://example.org/test');
    $urlDelivery['content'][$urlId] = 'invalid url';
    try { $resolve($urlDelivery); throw new LogicException('Malformed link accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'Invalid value for "Consultation link"')); }
    $state = json_decode(file_get_contents($file),true);
    $state['template']['revision']++;
    file_put_contents($file,json_encode($state));
    try { Connection::syncLayout($dir,$key,$replacement,$newProjection); throw new LogicException('An outside edit was accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'remote template changed')); }
    $defaults = ['service'=>$other];
    $existing = ['page_type'=>'service','path_prefix'=>'/another/','template_id'=>$other];
    $seed = ['settings'=>['revision'=>7,'defaults'=>$defaults,'routes'=>[$existing]],'template'=>null];
    file_put_contents($file,json_encode($seed));
    $root = $dir.'/section-site';
    Connection::handle($root,$key,$credentials);
    $section = ['route'=>['path_prefix'=>'/shop/zonadvies/','installation_path'=>'/shop/']]+$projection;
    $syncSection = fn () => Connection::syncLayout($root,$key,$scope,$section);
    touch($file.'.reject-next');
    try { $syncSection(); throw new LogicException('Reported success for an uncommitted route'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'did not confirm')); }
    $beforeRetry = json_decode(file_get_contents($file),true);
    checked($beforeRetry['settings'] === $seed['settings']);
    touch($file.'.lose-ack');
    $registered = $syncSection();
    $saved = json_decode(file_get_contents($file),true);
    checked($saved['template'] === $beforeRetry['template'] && $saved['settings']['revision'] === 8 && !is_file($file.'.lose-ack'));
    checked($saved['settings']['defaults'] === $defaults && $saved['settings']['routes'] === [
        $existing,$section['route']+['page_type'=>'service','template_id'=>$registered['template_id']]]);
    checked($syncSection() === $registered && json_decode(file_get_contents($file),true) === $saved);
    $saved['settings']['routes'][1]['template_id'] = $other;
    file_put_contents($file,json_encode($saved));
    try { $syncSection(); throw new LogicException('A competing route was overwritten'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'owns this section URL')); }
    checked(json_decode(file_get_contents($file),true) === $saved);
    echo "Template creation, default routing, repeat sync, updates, frozen revisions and conflict checks passed\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
