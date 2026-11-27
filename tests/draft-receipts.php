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
    $link = ['id'=>'link','label'=>'Advieslink','value_type'=>'url'] + $field;
    $email = ['id'=>'email','label'=>'Contact','value_type'=>'email'] + $field;
    $contact = ['id'=>'appointment','label'=>'Afspraak'] + $email;
    $caption = ['id'=>'caption','label'=>'Button text']+$field;
    $bounded = clone $example->getFieldLayout()->getFieldByHandle('bodyHeading');
    $bounded->charLimit = 120;
    $bounded->byteLimit = 250;
    if (\InSpace\NovaCraft\NativeField::characterLimit($bounded) !== null) { throw new RuntimeException('Misreported a Craft byte limit as characters.'); }
    $bounded->byteLimit = null;
    $field['constraints'] = ['max_length'=>\InSpace\NovaCraft\NativeField::characterLimit($bounded)];
    if ($field['constraints']['max_length'] !== 120) { throw new RuntimeException('Missing native Craft character limit.'); }
    $fields = [$field,$caption,$link,$email,$contact];
    $delivery['configuration'] = ['id'=>$template,'revision'=>1,'page_type'=>'service','name'=>'Region','groups'=>[],'fields'=>$fields];
    $delivery['content'] = ['heading'=>'Lokale inspectie','link'=>'https://example.org/advies','email'=>'inspectie@example.test','appointment'=>'eerste@example.test'];
    $delivery['content']['caption'] = 'Advies & uitleg';
    $authority = ['scope'=>$plan['scope'],'template'=>['page_type'=>'service','name'=>'Region','definition'=>['fields'=>$fields]],
        'targets'=>['heading'=>'bodyHeading','caption'=>'label:adviceLink','link'=>'adviceLink','email'=>'adviceEmail','appointment'=>'measureContact'],'omissions'=>['editorNote','label:measureContact'],
        'example'=>\InSpace\NovaCraft\DraftWriter::captureExample($example)];
    $folder = $dir.'/templates/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    mkdir($folder,0700,true);
    file_put_contents($folder.'/'.$template.'-1.json',json_encode($authority,JSON_THROW_ON_ERROR));
    $omitted = ['omissions'=>[...$authority['omissions'],'adviesBeelden','demoArtikelen','adviesThemas']]+$authority;
    file_put_contents($folder.'/'.$template.'-3.json',json_encode($omitted,JSON_THROW_ON_ERROR));
    $draftDelivery = $delivery;
    $draftDelivery['configuration']['revision'] = 3;
    $bytes = json_encode($draftDelivery,JSON_THROW_ON_ERROR);
    $deliver = fn () => \InSpace\NovaCraft\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,(string)$actor->id,$attempt,'"'.hash('sha256',$bytes).'"');
    $listing = ['id'=>$delivery['id'],'content_item_version_id'=>$delivery['content_item_version_id'],
        'source_sha256'=>$delivery['source_sha256'],'created_at'=>'2026-01-01T00:00:00Z'];
    $second = ['id'=>'00000000-0000-4000-8000-000000000099']+$listing;
    $now = 1000;
    $calls = 0;
    $discover = static function ($cursor) use ($listing,$second,&$calls) {
        if (($calls++ === 0 ? null : '2') !== $cursor) { throw new LogicException('Lost the discovery checkpoint.'); }
        return json_encode(['items'=>$cursor === null ? [$listing,$second] : [],'next_cursor'=>'2'],JSON_THROW_ON_ERROR);
    };
    $run = function () use ($dir,$origin,$site,$discover,$deliver,$listing,&$now) {
        $queue = \InSpace\NovaCraft\DeliveryWorker::run($dir,$origin,$site,$discover,static function ($item) use ($deliver,$listing) {
            if ($item !== $listing) { return 'independent item'; }
            return $deliver();
        },$now);
        $now += 3600;
        if (isset($queue['errors'][$listing['id']])) {
            if ($now === 4600 && $queue['items'] !== ['independent item']) { throw new LogicException('Blocked another queued delivery.'); }
            throw new RuntimeException($queue['errors'][$listing['id']]);
        }
        if ($queue['pending'] || count($queue['items']) !== 1) { throw new LogicException('Unexpected queue state.'); }
        return $queue['items'][0];
    };
    try { $run(); throw new LogicException('Accepted an acknowledgment for another event.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'identity mismatch')) { throw $e; } }
    foreach (['received_complete','publication_succeeded'] as $stage) {
        try { $run(); throw new LogicException('Missing receipt failure.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'HTTP 503')) { throw $e; } }
        $draft = Entry::find()->uri($uri)->siteId($example->siteId)->drafts(null)->status(null)->one();
        if (($stage === 'received_complete') === (bool)$draft) { throw new RuntimeException('Native write occurred in the wrong phase.'); }
    }
    $id = $run();
    if ($id !== $deliver() || !$draft || !$draft->getIsUnpublishedDraft() || (string)$draft->id !== $id || $draft->bodyHeading !== 'Lokale inspectie') {
        throw new RuntimeException('Receipt recovery produced a different native draft.');
    }
    foreach (['adviesBeelden','demoArtikelen','adviesThemas'] as $handle) {
        if (!$example->getFieldValue($handle)->exists() || $draft->getFieldValue($handle)->status(null)->exists()) {
            throw new RuntimeException('The receipted draft did not omit the populated example relationship.');
        }
    }
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (array_column($history,'kind') !== ['received_complete','received_complete','received_complete','publication_succeeded','publication_succeeded']
        || $history[0] !== $history[1] || $history[1] !== $history[2] || $history[3] !== $history[4] || $history[0]['event_id'] === $history[3]['event_id']
        || $history[3]['publication']['native']['id'] !== $id || $history[3]['publication']['url_status'] !== 'provisional') {
        throw new RuntimeException('Incorrect receipt identity, order or native evidence.');
    }
    // Share an isolated connection between the HTTP controller and the shipped worker.
    $cliRoot = $dir.'/cli-storage';
    $private = $cliRoot.'/nova-private';
    $cliKey = Craft::$app->getConfig()->getGeneral()->securityKey;
    $secret = bin2hex(random_bytes(32));
    \InSpace\NovaCraft\Connection::handle($private,$cliKey,['operation'=>'save','base_url'=>$origin,'site_id'=>$site,
        'token'=>'local-receipt-test','posting_user_id'=>(string)$actor->id,'webhook_secret'=>$secret]);
    $cliFolder = $private.'/templates/'.basename($folder);
    mkdir($cliFolder,0700,true);
    copy($folder.'/'.$template.'-1.json',$cliFolder.'/'.$template.'-1.json');
    $delivery['id'] = '00000000-0000-4000-8000-000000000008';
    $delivery['url'] .= '-worker';
    $workerSnapshot = $delivery;
    $workerSnapshot['url_family'] = ['url_group_id'=>'32','primary_url_id'=>$delivery['url_id'],'primary_url'=>parse_url($delivery['url'],PHP_URL_PATH),'primary_language'=>$delivery['language']];
    file_put_contents($dir.'/history.snapshot',json_encode($workerSnapshot,JSON_THROW_ON_ERROR));
    // Use Craft's real HTTP front controller and let its shutdown handler launch the worker.
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $webAddress = stream_socket_get_name($socket,false);
    fclose($socket);
    $web = proc_open([PHP_BINARY,'-S',$webAddress,'-t','/app/web','/app/web/index.php'],
        [1=>['file',$dir.'/web.log','a'],2=>['file',$dir.'/web.log','a']],$pipes,'/app',['CRAFT_STORAGE_PATH'=>$cliRoot]+getenv());
    try {
        for ($i=0;$i<100;$i++) {
            if ($probe=@stream_socket_client('tcp://'.$webAddress)) { fclose($probe); break; }
            usleep(20000);
        }
        $body = json_encode(['event'=>'content.ready','content_id'=>'13','site'=>$site,'version'=>1],JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256',$timestamp.'.'.$body,$secret);
        $request = curl_init('http://'.$webAddress.'/actions/nova/ready/index');
        curl_setopt_array($request,[CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Host: localhost:18751','X-Nova-Timestamp: '.$timestamp,'X-Nova-Signature: sha256='.$signature]]);
        $response = curl_exec($request);
        if (curl_getinfo($request,CURLINFO_RESPONSE_CODE) !== 202 || empty(json_decode((string)$response,true)['wake_accepted'])) {
            throw new RuntimeException('Craft did not acknowledge the signed HTTP notification.');
        }
        $wake = \InSpace\NovaCraft\ReadyWake::path($private,$origin,$site);
        for ($i=0;$i<200 && \InSpace\NovaCraft\ReadyWake::pending($wake);$i++) { usleep(100000); }
        $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
        $last = end($events);
        if (array_column(array_slice($events,count($history)),'kind') !== ['received_complete','publication_succeeded']
            || $last['delivery_id'] !== $delivery['id']
            || \InSpace\NovaCraft\ReadyWake::pending($wake)) {
            throw new RuntimeException('The signed HTTP notification did not finish the native draft and receipt.');
        }
        $state = \InSpace\NovaCraft\Connection::handle($private,$cliKey,[]);
        $blocked = array_column($state['failed_deliveries'],null,'id')['00000000-0000-4000-8000-0000000000dc'] ?? [];
        if (($blocked['block_reason'] ?? null) !== 'remote_identity_conflict' || !$blocked['blocked'] || $blocked['failures'] !== 1) {
            throw new RuntimeException('HTTP 412 did not block the conflicting delivery on its first fetch.');
        }
        $goneId = '00000000-0000-4000-8000-0000000000de';
        $goneLogs = array_values(array_filter($state['log'],fn ($row)=>$row['id'] === $goneId));
        if (count($goneLogs) !== 1 || $goneLogs[0]['message'] !== 'Delivery superseded by posting-service (HTTP 410)'
            || in_array($goneId,array_column($state['failed_deliveries'],'id'),true)) {
            throw new RuntimeException('The withdrawn delivery was not retired and logged.');
        }
        echo "Craft acknowledged a signed HTTP notification and fetched, wrote and reported the mapped draft.\n";
    } finally {
        proc_terminate($web);
        proc_close($web);
    }
    for ($pass=0;$pass<2;$pass++) {
        $child = proc_open([PHP_BINARY,__DIR__.'/../bin/inspect-deliveries.php','--work-drafts','--storagePath='.$cliRoot],
            [1=>['pipe','w'],2=>['pipe','w']],$pipes,'/app',['NOVA_POSTING_USER_ID'=>(string)$actor->id]+getenv());
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($child) !== 0) { throw new RuntimeException('Worker command failed: '.$output.$error); }
        $result = json_decode($output,true,flags:JSON_THROW_ON_ERROR);
        if ($result['next_cursor'] !== '1' || $result['pending'] !== 0 || count($result['items']) !== 0) {
            throw new RuntimeException('Worker command failed to resume discovery.');
        }
        if ($pass === 0) {
            $created = Entry::find()->id($last['publication']['native']['id'])->siteId($example->siteId)->drafts(null)->status(null)->one();
            if (!$created || !$created->getIsUnpublishedDraft() || $created->uri !== $uri.'-worker' || $created->bodyHeading !== 'Lokale inspectie'
                || $created->adviceLink?->getUrl() !== 'https://example.org/advies#advies') {
                throw new RuntimeException('Worker command did not produce the mapped native draft.');
            }
        }
    }
    echo "Two subsequent worker invocations resumed at the saved cursor.\n";
    $log = \InSpace\NovaCraft\Connection::handle($private,$cliKey,[])['log'];
    if ($log[0]['id'] !== $delivery['id'] || $log[0]['message'] !== 'Draft delivery confirmed · Entry ID '.$created->id) {
        throw new RuntimeException('Connection log did not identify the confirmed native draft.');
    }
    $publish = ['id'=>'00000000-0000-4000-8000-000000000088','url'=>rtrim($example->getSite()->getBaseUrl(),'/').'/'.$uri.'-public','publication_status'=>'publish']+$delivery;
    $publicBytes = json_encode($publish,JSON_THROW_ON_ERROR);
    $publicRun = fn (&$receipt = null) => \InSpace\NovaCraft\Connection::deliverDraft($dir,$key,$origin,$site,$publicBytes,(string)$actor->id,$attempt,'"'.hash('sha256',$publicBytes).'"',true,$receipt);
    $settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'posting_user_id'=>(string)$actor->id];
    \InSpace\NovaCraft\Connection::handle($dir,$key,$settings);
    try { $publicRun(); throw new LogicException('Draft-only connection accepted a public entry.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'limited to draft')) { throw $e; } }
    \InSpace\NovaCraft\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery']);
    $publicId = $publicRun($confirmed);
    if ($confirmed['cms_status'] !== 'live' || (string)$confirmed['native']['id'] !== (string)$publicId
        || $publicRun($replayed) !== $publicId || $replayed !== $confirmed) {
        throw new RuntimeException('The worker result did not retain the acknowledged native publication on replay.');
    }
    $live = Entry::find()->id($publicId)->siteId($example->siteId)->one();
    $guest = file_get_contents('http://127.0.0.1/'.$uri.'-public',false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $publication = end($history)['publication'];
    if (!$live || !$live->getIsCanonical() || $live->getStatus() !== Entry::STATUS_LIVE || !str_contains($guest,'Lokale inspectie')
        || !str_contains($guest,'href="mailto:eerste@example.test?subject=Inmeten"') || !str_contains($guest,'>Advies &amp; uitleg</a>')
        || $live->measureContact->getLabel(true) !== null
        || $publication['cms_status'] !== 'live' || $publication['url_status'] !== 'final' || $publication['url'] !== $publish['url'] || $publicRun() !== $publicId) {
        throw new RuntimeException('Public Craft entry, guest URL, receipt or replay mismatch.');
    }
    echo "Public entry, mapped guest page, final receipt and replay passed.\n";
    $links = new DOMDocument();
    $links->loadHTML($guest,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($links);
    $related = $xp->query('//aside[@aria-label="Gerelateerde artikelen"]//a');
    if ($related->length !== 2 || !str_ends_with($related[0]->getAttribute('href'),'/atelierprojecten/leeshoek')
        || !str_ends_with($related[1]->getAttribute('href'),'/materiaalnotities/geolied-eiken')
        || !str_ends_with($xp->evaluate('string(//aside[@aria-label="Onderwerpen"]//a/@href)'),'/themas/lichtregeling')) {
        throw new RuntimeException('Published article links or category changed.');
    }
    $live->setFieldValue('editorNote','Handmatig behouden');
    $live->setFieldValue('adviceLink',array_replace($live->adviceLink->serialize(),['urlSuffix'=>'#redactie']));
    $live->setFieldValue('measureContact',array_replace($live->measureContact->serialize(),['value'=>'mailto:eerste@example.test?subject=Bezoek','label'=>'Plan uw bezoek']));
    if (!Craft::$app->getElements()->saveElement($live)) { throw new RuntimeException('Cannot prepare editorial changes.'); }
    $secondVersion = ['id'=>'00000000-0000-4000-8000-000000000089','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'publication_status'=>'draft',
        'content'=>['heading'=>'Vervolgadvies','link'=>'https://example.org/vervolg','email'=>'vervolg@example.test','appointment'=>'planning+meet%balie@example.test']]+$publish;
    $secondVersion['content']['caption'] = 'Lees het vervolg';
    $apply = static function (array $version) use ($dir,$key,$origin,$site,$actor,$attempt) {
        $bytes = json_encode($version,JSON_THROW_ON_ERROR);
        return \InSpace\NovaCraft\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,(string)$actor->id,$attempt,'"'.hash('sha256',$bytes).'"',true);
    };
    try { $apply($secondVersion); throw new LogicException('Creation permission allowed an update to a live entry.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'live entry updates')) { throw $e; } }
    \InSpace\NovaCraft\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery_updates']);
    // Simulate a site's custom entry validator rejecting an update, including its submitted value in the error.
    $reject = static function ($event) use ($publicId) {
        $entry = $event->sender;
        if ((string)$entry->id === $publicId && $entry->bodyHeading === 'Vervolgadvies') {
            $entry->addError('field:bodyHeading','Unacceptable content: '.$entry->bodyHeading);
        }
    };
    \yii\base\Event::on(Entry::class,Entry::EVENT_AFTER_VALIDATE,$reject);
    try {
        $queue = $dir.'/validation-test';
        $item = array_intersect_key($secondVersion,$listing)+['created_at'=>$listing['created_at']];
        \InSpace\NovaCraft\DeliveryWorker::run($queue,$origin,$site,
            fn ($cursor)=>json_encode(['items'=>[$item],'next_cursor'=>'1']),fn ($job)=>$apply($secondVersion));
        $failure = \InSpace\NovaCraft\DeliveryWorker::failedDeliveries($queue,$origin,$site)[0]['error'] ?? '';
        $saved = Entry::find()->id($publicId)->siteId($example->siteId)->one();
        $label = $example->getFieldLayout()->getFieldByHandle('bodyHeading')->name;
        if (!str_contains($failure,$label) || str_contains($failure,'Vervolgadvies') || $saved->bodyHeading !== 'Lokale inspectie') {
            throw new RuntimeException('The native validation failure did not preserve the live entry and identify its field in the delivery log.');
        }
    } finally {
        \yii\base\Event::off(Entry::class,Entry::EVENT_AFTER_VALIDATE,$reject);
    }
    if ($apply($secondVersion) !== $publicId || $apply($secondVersion) !== $publicId) { throw new RuntimeException('Update changed native ID.'); }
    $current = Entry::find()->id($publicId)->siteId($example->siteId)->one();
    $guest = file_get_contents('http://127.0.0.1/'.$uri.'-public',false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n",'follow_location'=>0]]));
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (end($events)['publication']['cms_status'] !== 'live' || !str_contains($guest,'Vervolgadvies') || $current->editorNote !== 'Handmatig behouden'
        || !str_contains($guest,'href="mailto:vervolg@example.test"') || $current->adviceEmail !== 'vervolg@example.test'
        || $current->measureContact->getUrl() !== 'mailto:planning+meet%25balie@example.test?subject=Bezoek' || !str_contains($guest,'Plan uw bezoek')
        || !str_contains($guest,'>Lees het vervolg</a>') || $current->adviceLink->getUrl() !== 'https://example.org/vervolg#redactie') { throw new RuntimeException('Update lost mapped or editorial content.'); }
    foreach ([['version_number'=>1],['version_number'=>3,'domain_id'=>'999']] as $invalid) {
        try {
            $apply($invalid+['id'=>'00000000-0000-4000-8000-0000000000'.(isset($invalid['domain_id'])?'91':'90'),
                'content_item_version_id'=>'103']+$secondVersion);
            throw new LogicException('Accepted a stale or foreign version.');
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(),'owns this target') && !str_contains($e->getMessage(),'another source')) { throw $e; }
        }
    }
    echo "Newer Craft delivery retained the canonical ID, editorial note and native link settings. Rejected stale and foreign versions.\n";
    $promote = ['id'=>'00000000-0000-4000-8000-000000000092','url'=>rtrim($example->getSite()->getBaseUrl(),'/').'/'.$uri,'publication_status'=>'publish']+$secondVersion;
    $promotedId = $apply($promote);
    $promoted = Entry::find()->id($promotedId)->siteId($example->siteId)->one();
    if (!$promoted || $promoted->uri !== $uri || $promoted->getStatus() !== Entry::STATUS_LIVE || $promoted->uid !== $draft->uid
        || $apply($promote) !== $promotedId) { throw new RuntimeException('Could not promote the owned native draft.'); }
    echo "A later publish delivery promoted the original Craft draft to a live canonical entry.\n";
    $material = Entry::find()->section('materiaalnotities')->slug('geolied-eiken')->one();
    $capture = \InSpace\NovaCraft\DraftWriter::captureExample($material);
    [$first,$second] = $capture['matrixSources']['materiaalstappen'];
    [$grain,$edge] = $capture['matrixSources']['@children'][$second]['controlepunten'];
    $prefix = "matrix:materiaalstappen:$second:controlepunten:";
    $omitLabel = ['example'=>$capture,'values'=>[],'omit_on_create'=>["label:matrix:materiaalstappen:$second:adviceLink"]];
    \InSpace\NovaCraft\MatrixTargets::applyToExample($omitLabel);
    $linkSettings = $capture['fields']['materiaalstappen']['value'][1]['fields']['adviceLink']['value'];
    $linkSettings['label'] = null;
    if ($omitLabel['example']['fields']['materiaalstappen']['value'][1]['fields']['adviceLink']['value'] != $linkSettings) {
        throw new RuntimeException('Omitting the button text changed other Matrix link settings.');
    }
    $wrongType = ['example'=>$capture,'values'=>["matrix:materiaalstappen:$second:adviceEmail"=>'Ordinary copy'],'omit_on_create'=>[]];
    try {
        \InSpace\NovaCraft\MatrixTargets::applyToExample($wrongType);
        throw new LogicException('Accepted plain text for a Matrix email destination.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'field type changed')) { throw $e; } }
    $detail = ['id'=>'detail','label'=>'Controlepunt']+$field;
    $email = ['id'=>'advisor','label'=>'Material advisor','value_type'=>'email']+$field;
    $matrixFields = [$field,$detail,$email,['id'=>'caption','label'=>'Button text','required'=>false]+$field,
        ['id'=>'manual','label'=>'Manual URL','value_type'=>'url','required'=>false]+$field];
    $matrixUri = 'materiaalnotities/'.$slug;
    $matrixAuthority = ['scope'=>[$material->siteId,$material->sectionId,$material->typeId,$material->id],
        'template'=>['page_type'=>'service','name'=>'Region','definition'=>['fields'=>$matrixFields]],
        'targets'=>['heading'=>"matrix:materiaalstappen:$second:title",'detail'=>$prefix.$edge.':demoBody','advisor'=>"matrix:materiaalstappen:$second:adviceEmail",
            'caption'=>"label:matrix:materiaalstappen:$second:adviceLink",'manual'=>"matrix:materiaalstappen:$second:adviceLink"],
        'omissions'=>["matrix:materiaalstappen:$first:demoBody",$prefix.$grain.':demoBody'],'example'=>$capture];
    file_put_contents($folder.'/'.$template.'-2.json',json_encode($matrixAuthority,JSON_THROW_ON_ERROR));
    $matrixDelivery = ['id'=>'00000000-0000-4000-8000-000000000097','url'=>'http://localhost:18751/'.$matrixUri,
        'configuration'=>['revision'=>2,'fields'=>$matrixFields]+$delivery['configuration'],
        'content'=>['heading'=>'Controle na montage','detail'=>'Loop de randen na.','advisor'=>'draft@example.test',
            'caption'=>'Open de handleiding','manual'=>'https://example.test/draft']]+$delivery;
    $draftMatrixId = $apply($matrixDelivery);
    $promoteMatrix = ['id'=>'00000000-0000-4000-8000-000000000098','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('f',64),'publication_status'=>'publish','content'=>['heading'=>'Afwerking na montage','detail'=>'Inspecteer de afgewerkte rand.',
            'advisor'=>'afwerking@example.test','manual'=>'https://example.test/manual']]+$matrixDelivery;
    $liveMatrixId = $apply($promoteMatrix);
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $guest = file_get_contents('http://127.0.0.1/'.$matrixUri,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n"]]));
    $document = new DOMDocument();
    $document->loadHTML($guest,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $manualLinks = (new DOMXPath($document))->query('//a[@href="https://example.test/manual#montage"]');
    $manual = $manualLinks->item(0);
    if ($draftMatrixId !== $liveMatrixId || end($events)['publication']['url_status'] !== 'final' ||
        !str_contains($guest,'<h2>Afwerking na montage</h2>') || !str_contains($guest,'<h3>Voel het oppervlak</h3><p>Inspecteer de afgewerkte rand.</p>')
        || !str_contains($guest,'href="mailto:afwerking@example.test"')
        || $manualLinks->length !== 1 || $manual->textContent !== 'Open de handleiding' || $manual->getAttribute('target') !== '_blank'
        || !in_array('noopener',explode(' ',$manual->getAttribute('rel')),true)
        || str_contains($guest,'Volg de lijnen van het eiken.') || str_contains($guest,'Bekijk het materiaal bij daglicht.')) {
        throw new RuntimeException('Matrix draft promotion, mapped heading or create-only omission failed.');
    }
    $captionUpdate = ['id'=>'00000000-0000-4000-8000-000000000099','version_number'=>3,'content_item_version_id'=>'103',
        'source_sha256'=>str_repeat('9',64)]+$promoteMatrix;
    unset($captionUpdate['content']['manual']);
    $captionUpdate['content']['caption'] = 'Bekijk de montagehandleiding';
    if ($apply($captionUpdate) !== $liveMatrixId) { throw new RuntimeException('Matrix label update changed entry identity.'); }
    $guest = file_get_contents('http://127.0.0.1/'.$matrixUri,false,stream_context_create(['http'=>['header'=>"Host: localhost:18751\r\n"]]));
    $document->loadHTML($guest,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $manual = (new DOMXPath($document))->query('//a[@href="https://example.test/manual#montage"]')->item(0);
    if ($manual?->textContent !== 'Bekijk de montagehandleiding' || $manual->getAttribute('target') !== '_blank') {
        throw new RuntimeException('Independent Matrix label update changed the destination or button settings.');
    }
    echo "Matrix draft omission and mapped update verified on promotion and final receipt.\n";
    echo "Receipt retries replayed both events around one verified native draft.\n";
    $collision = ['id'=>'00000000-0000-4000-8000-0000000000cf','url'=>$example->getUrl()]+$publish;
    $historyFile = $dir.'/history';
    $offset = count(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR));
    touch($historyFile.'.lose-failure-ack');
    try { $apply($collision); throw new LogicException('Accepted lost failure acknowledgment.'); }
    catch (\InSpace\NovaCraft\ServiceReadError $e) {
        if ($e->getCode() !== 503 || $e->retryAt(1000) !== 1900) { throw $e; }
    }
    for ($pass=0;$pass<2;$pass++) {
        try { $apply($collision); throw new LogicException('Returned a native ID for an occupied URL.'); }
        catch (\InSpace\NovaCraft\ReportedPublicationFailure $e) {}
    }
    $events = array_slice(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR),$offset);
    if (array_column($events,'kind') !== ['received_complete','publication_failed','publication_failed']
        || $events[1] !== $events[2] || $events[1]['reason'] !== 'destination_url_occupied' || isset($events[1]['publication'])) {
        throw new RuntimeException('The collision did not retain its failure receipt across retries.');
    }
    echo "An occupied destination reported one stable failure event and replayed its acknowledgment.\n";
    $withdrawn = ['id'=>'00000000-0000-4000-8000-0000000000df']+$collision;
    touch($historyFile.'.withdraw');
    for ($pass=0;$pass<2;$pass++) {
        try { $apply($withdrawn); throw new LogicException('Accepted withdrawn delivery.'); }
        catch (\InSpace\NovaCraft\ServiceReadError $e) { if ($e->getCode() !== 410) { throw $e; } }
    }
    $path = $dir.'/attempts/'.hash('sha256',json_encode([$origin,$site,$withdrawn['id'],$attempt],JSON_THROW_ON_ERROR));
    $journal = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $withdrawn['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_failed'] || $journal['phase'] !== 'retired'
        || $journal['event'] !== $events[1] || json_decode($journal['bytes'],true) !== $withdrawn) {
        throw new RuntimeException('A withdrawn attempt lost its evidence or resent a receipt.');
    }
    echo "A withdrawn attempt retained its snapshot and pending receipt without resending.\n";
    $conflict = ['id'=>'00000000-0000-4000-8000-0000000000cc','url'=>$delivery['url'].'-conflict']+$delivery;
    touch($historyFile.'.conflict');
    try { $apply($conflict); throw new LogicException('Accepted a conflicting receipt.'); }
    catch (\InSpace\NovaCraft\ServiceReadError $e) { if ($e->getCode() !== 409) { throw $e; } }
    touch($historyFile.'.denied');
    try { $apply($conflict); throw new LogicException('Accepted a denied receipt.'); }
    catch (\InSpace\NovaCraft\ServiceReadError $e) { if ($e->getCode() !== 403) { throw $e; } }
    $confirmedId = $apply($conflict);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $conflict['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_succeeded','publication_succeeded','publication_succeeded']
        || $events[1] !== $events[2] || $events[2] !== $events[3] || (string)$confirmedId !== $events[1]['publication']['native']['id']) {
        throw new RuntimeException('Resolving the receipt conflict changed the saved native identity or receipt.');
    }
    echo "A conflict after the native save retained the same page and receipt on resume.\n";
} finally {
    $conflictPage = Entry::find()->uri($uri.'-conflict')->siteId($example->siteId)->drafts(null)->status(null)->one();
    if ($conflictPage && $conflictPage->getIsUnpublishedDraft() && $conflictPage->slug === $slug.'-conflict') { Craft::$app->getElements()->deleteElement($conflictPage); }
    if (isset($matrixUri)) {
        $matrixPage = Entry::find()->uri($matrixUri)->siteId($example->siteId)->drafts(null)->status(null)->one();
        if ($matrixPage && $matrixPage->slug === $slug) { Craft::$app->getElements()->deleteElement($matrixPage); }
    }
    $live = Entry::find()->uri($uri.'-public')->siteId($example->siteId)->status(null)->one();
    if ($live && $live->slug === $slug.'-public') { Craft::$app->getElements()->deleteElement($live); }
    proc_terminate($service);
    proc_close($service);
    $draft = Entry::find()->uri($uri)->siteId($example->siteId)->drafts(null)->status(null)->one();
    if ($draft && $draft->slug === $slug) { Craft::$app->getElements()->deleteElement($draft); }
    $cliDraft = Entry::find()->uri($uri.'-worker')->siteId($example->siteId)->drafts(null)->status(null)->one();
    if ($cliDraft && $cliDraft->getIsUnpublishedDraft() && $cliDraft->slug === $slug.'-worker') { Craft::$app->getElements()->deleteElement($cliDraft); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
