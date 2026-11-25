<?php
use craft\elements\Entry;
use craft\elements\User;
use InSpace\NovaCraft\controllers\DraftController;
use yii\web\ForbiddenHttpException;

$_SERVER['SCRIPT_FILENAME'] = '/app/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/admin/nova';
$_SERVER['HTTP_HOST'] = 'localhost:18751';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'POST';
require '/app/bootstrap.php';
$app = require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/web.php';
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
if (rtrim($app->getSites()->getPrimarySite()->getBaseUrl(),'/') !== 'http://localhost:18751') {
    throw new RuntimeException('This check requires the local Craft preview.');
}
$app->getConfig()->getGeneral()->allowAdminChanges = false;
$actor = $app->getUsers()->getUserByUsernameOrEmail('editor');
$app->getUser()->setIdentity($actor);
$controller = new DraftController('draft',$app->getPlugins()->getPlugin('nova'));
try {
    $controller->requireAdmin();
    throw new LogicException('Production guard is not active.');
} catch (ForbiddenHttpException $expected) {}
$controller->actionConnection();
$example = Entry::find()->section('zonadvies')->slug('screens')->one();
$app->getRequest()->setBodyParams(['entryId'=>$example->id,'siteId'=>$example->siteId,'field'=>'bodyHeading','operation'=>'read','contentType'=>'service']);
$controller->actionRule();
if ($app->getResponse()->getStatusCode() !== 200) { throw new RuntimeException('Production admin failed the layout check.'); }
$app->getUser()->setIdentity(new User(['id'=>999999,'admin'=>false]));
try {
    $controller->actionConnection();
    throw new LogicException('Non-admin accessed connection settings.');
} catch (ForbiddenHttpException $expected) {}
echo "Production-mode NOVA admin access and non-admin exclusion passed\n";
