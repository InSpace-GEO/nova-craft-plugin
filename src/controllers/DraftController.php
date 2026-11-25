<?php

namespace InSpace\NovaCraft\controllers;

use Craft;
use craft\elements\Entry;
use craft\fields\PlainText;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\Response;

final class DraftController extends Controller
{
    public function actionCreate(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('accessPlugin-nova');
        $request = Craft::$app->getRequest();
        $entry = Entry::find()->id($request->getRequiredBodyParam('entryId'))
            ->siteId($request->getRequiredBodyParam('siteId'))->one();
        $user = Craft::$app->getUser()->getIdentity();
        if (!$entry || !$entry->canSave($user) || !$entry->sectionId) {
            throw new BadRequestHttpException('Choose an editable entry.');
        }
        $handle = $request->getRequiredBodyParam('field');
        $value = $request->getRequiredBodyParam('value');
        $field = $entry->getFieldLayout()->getFieldByHandle($handle);
        if (!$field instanceof PlainText || !is_string($value)) {
            throw new BadRequestHttpException('Choose a plain-text field on this entry.');
        }
        $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id, 'NOVA field preview', null, [
            'fieldValues' => [$handle => $value],
        ]);
        return $this->redirect($draft->getCpEditUrl());
    }
}
