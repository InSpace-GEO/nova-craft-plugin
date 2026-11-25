<?php

namespace InSpace\NovaCraft;

use craft\web\AssetBundle;

class PreviewAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/resources';
        $this->js = ['preview.js'];
        $this->css = ['editor.css'];
        parent::init();
    }
}
