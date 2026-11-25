<?php

namespace InSpace\NovaCraft\controllers;

use Craft;
use craft\elements\Entry;
use craft\fields\PlainText;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\Response;
use InSpace\NovaCraft\LayoutRules;

final class DraftController extends Controller
{
    private function editableField(): array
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
        $field = $entry->getFieldLayout()->getFieldByHandle($handle);
        if (!$field instanceof PlainText) {
            throw new BadRequestHttpException('Choose a plain-text field on this entry.');
        }
        return [$entry, $handle, $user];
    }

    public function actionRule(): Response
    {
        [$entry, $handle] = $this->editableField();
        $this->requireAdmin();
        $available = [];
        foreach ($entry->getFieldLayout()->getCustomFields() as $field) {
            if ($field instanceof PlainText) { $available[$field->handle] = true; }
        }
        try {
            return $this->asJson(LayoutRules::handle(Craft::$app->getPath()->getStoragePath() . '/nova-layouts',
                [$entry->siteId, $entry->sectionId, $entry->typeId, $entry->id], $handle, Craft::$app->getRequest()->getBodyParams(), $available));
        } catch (\InvalidArgumentException $error) {
            throw new BadRequestHttpException($error->getMessage());
        }
    }

    public function actionCreate(): Response
    {
        [$entry, $handle, $user] = $this->editableField();
        $value = Craft::$app->getRequest()->getRequiredBodyParam('value');
        if (!is_string($value)) { throw new BadRequestHttpException('Enter plain text.'); }
        $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id, 'NOVA field preview', null, [
            'fieldValues' => [$handle => $value],
        ]);
        return $this->redirect($draft->getCpEditUrl());
    }
}
