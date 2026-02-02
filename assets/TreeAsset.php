<?php

declare(strict_types=1);

namespace common\treeModule\assets;

use yii\web\AssetBundle;

/**
 * TreeAsset - бандл для TypeScript Tree Widget
 *
 * Подключает скомпилированный виджет из /app/common/treeWidget/dist
 */
class TreeAsset extends AssetBundle
{
    public $sourcePath = '@common/treeWidget/dist';

    public $css = [
        'styles.css',
    ];

    public $js = [
        'index.js',
    ];

    // IIFE формат - не нужен type: module
    public $jsOptions = [];

}
