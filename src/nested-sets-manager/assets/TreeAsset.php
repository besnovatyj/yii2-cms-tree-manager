<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager\assets;

use yii\web\AssetBundle;

/**
 * TreeAsset - бандл для TypeScript Tree Widget
 *
 * Подключает скомпилированный виджет из 'assets/dist' пакета (сборка esbuild.js в корне
 * пакета: тонкая обёртка assets/src над npm-ядром @besnovatyj/tree-widget-core).
 * До фазы 2 разделения (TODO.MD) источником был '@Besnovatyj/TreeManager/widget/dist'.
 */
class TreeAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/../../../assets/dist';

    public $css = [
        'styles.css',
    ];

    public $js = [
        'index.js',
    ];

    // IIFE формат - не нужен type: module
    public $jsOptions = [];

}
