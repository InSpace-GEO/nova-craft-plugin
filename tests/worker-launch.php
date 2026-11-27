<?php
namespace InSpace\NovaCraft;

require __DIR__.'/../src/ReadyWake.php';

// Exercise launch failures that occur after the executable and worker preflight succeeds.
function proc_open($command,$descriptors,&$pipes,$cwd) {
    if ($GLOBALS['launchMode'] === 'warning') { throw new \ErrorException('Synthetic process warning'); }
    if ($GLOBALS['launchMode'] === 'failure') { return false; }
    return \proc_open($command,$descriptors,$pipes,$cwd);
}

$directory = sys_get_temp_dir().'/nova-launch-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
$worker = $directory.'/worker.php';
file_put_contents($worker,'<?php if ($argv[1] === "--consume-ready") { file_put_contents(__DIR__."/started","yes"); }');
try {
    foreach (['failure','warning'] as $launchMode) {
        if (ReadyWake::runAfterResponse($directory,$worker)) { throw new \RuntimeException('Acknowledged a failed launch.'); }
    }
    $launchMode = 'success';
    if (!ReadyWake::runAfterResponse($directory,$worker)) { throw new \RuntimeException('Failed to launch local worker.'); }
    $deadline = microtime(true)+5;
    while (!is_file($directory.'/started') && microtime(true)<$deadline) { usleep(10000); }
    if (!is_file($directory.'/started')) { throw new \RuntimeException('Worker launch was deferred until shutdown.'); }
    echo "Worker started before shutdown; failed launches remained retryable.\n";
} finally {
    if (is_file($directory.'/started')) { unlink($directory.'/started'); }
    unlink($worker);
    rmdir($directory);
}
