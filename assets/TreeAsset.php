<?php

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager\assets;

use yii\web\AssetBundle;

/**
 * TreeAsset - бандл для TypeScript Tree Widget
 *
 * Подключает скомпилированный виджет из '@Besnovatyj/TreeManager/widget/dist'
 */
class TreeAsset extends AssetBundle
{
    public $sourcePath = '@Besnovatyj/TreeManager/widget/dist';

    public $css = [
        'styles.css',
    ];

    public $js = [
        'index.js',
    ];

    // IIFE формат - не нужен type: module
    public $jsOptions = [];

}
