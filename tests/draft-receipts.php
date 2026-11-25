<?php
use craft\elements\Entry;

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
    'values'=>['title'=>'Local review','bodyHeading'=>'Lokale inspectie','demoBody'=>'0'],'omit_on_create'=>['editorNote']];
mkdir($dir,0700);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$origin = 'http://'.$address;
$service = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/receipt-service.php'],[1=>['file',$dir.'/http.log','a'],2=>['file',$dir.'/http.log','a']],$pipes,null,['NOVA_TEST_RECEIPTS'=>$dir.'/history']);
try {
    for ($i=0;$i<100;$i++) {
        if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; }
        usleep(20000);
    }
    $site = $delivery['site_id'];
    $key = random_bytes(32);
    \InSpace\NovaCraft\Connection::handle($dir,$key,['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>'local-receipt-test']);
    $template = '00000000-0000-4000-8000-000000000003';
    $attempt = '00000000-0000-4000-8000-000000000004';
    $field = ['id'=>'heading','label'=>'Heading','required'=>true,'value_type'=>'text','constraints'=>[]];
    $delivery['configuration'] = ['id'=>$template,'revision'=>1,'page_type'=>'service','name'=>'Region','groups'=>[],'fields'=>[$field]];
    $delivery['content'] = ['heading'=>'Lokale inspectie'];
    $authority = ['scope'=>$plan['scope'],'template'=>['page_type'=>'service','name'=>'Region','definition'=>['fields'=>[$field]]],
        'targets'=>['heading'=>'bodyHeading'],'omissions'=>['editorNote']];
    $folder = $dir.'/templates/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    mkdir($folder,0700,true);
    file_put_contents($folder.'/'.$template.'-1.json',json_encode($authority,JSON_THROW_ON_ERROR));
    $bytes = json_encode($delivery,JSON_THROW_ON_ERROR);
    $run = fn () => \InSpace\NovaCraft\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,(string)$actor->id,$attempt,'"'.hash('sha256',$bytes).'"');
    try { $run(); throw new LogicException('Accepted an acknowledgment for another event.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'identity mismatch')) { throw $e; } }
    foreach (['received_complete','publication_succeeded'] as $stage) {
        try { $run(); throw new LogicException('Missing receipt failure.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'HTTP 503')) { throw $e; } }
        $draft = Entry::find()->uri($uri)->siteId($example->siteId)->drafts(null)->status(null)->one();
        if (($stage === 'received_complete') === (bool)$draft) { throw new RuntimeException('Native write occurred in the wrong phase.'); }
    }
    $id = $run();
    if ($id !== $run() || !$draft || !$draft->getIsUnpublishedDraft() || (string)$draft->id !== $id || $draft->bodyHeading !== 'Lokale inspectie') {
        throw new RuntimeException('Receipt recovery produced a different native draft.');
    }
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (array_column($history,'kind') !== ['received_complete','received_complete','received_complete','publication_succeeded','publication_succeeded']
        || $history[0] !== $history[1] || $history[1] !== $history[2] || $history[3] !== $history[4] || $history[0]['event_id'] === $history[3]['event_id']
        || $history[3]['publication']['native']['id'] !== $id || $history[3]['publication']['url_status'] !== 'provisional') {
        throw new RuntimeException('Incorrect receipt identity, order or native evidence.');
    }
    echo "Receipt retries replayed both events around one verified native draft.\n";
} finally {
    proc_terminate($service);
    proc_close($service);
    $draft = Entry::find()->uri($uri)->siteId($example->siteId)->drafts(null)->status(null)->one();
    if ($draft && $draft->getIsUnpublishedDraft() && $draft->slug === $slug) { Craft::$app->getElements()->deleteElement($draft); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
