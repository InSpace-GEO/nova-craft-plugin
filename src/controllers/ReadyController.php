<?php
namespace InSpace\NovaCraft\controllers;

use Craft;
use craft\web\Controller;
use InSpace\NovaCraft\Connection;
use InSpace\NovaCraft\ReadyWake;
use yii\web\Response;

final class ReadyController extends Controller
{
    public $enableCsrfValidation = false;

    public function init(): void
    {
        $this->allowAnonymous = true;
        parent::init();
    }

    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $status = Connection::acceptReady(Craft::$app->getPath()->getStoragePath().'/nova-private',
            Craft::$app->getConfig()->getGeneral()->securityKey,$request->getRawBody(),
            (string)$request->headers->get('X-Nova-Timestamp'),(string)$request->headers->get('X-Nova-Signature'));
        if ($status === 202 && !ReadyWake::runAfterResponse(CRAFT_BASE_PATH,dirname(__DIR__,2).'/bin/inspect-deliveries.php')) {
            $status = 503;
        }
        $response = $this->asJson($status === 202 ? ['accepted'=>true,'wake_accepted'=>true] : ['accepted'=>false]);
        $response->setStatusCode($status);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }
}
