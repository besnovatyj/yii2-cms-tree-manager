<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager;

use Besnovatyj\TreeManager\Manager\assets\TreeAsset;
use yii\base\InvalidConfigException;
use yii\base\Widget;
use yii\helpers\Html;
use yii\helpers\Json;

/**
 * TreeWidget - универсальный виджет для управления Nested Sets
 *
 * Использует TypeScript виджет из npm-ядра '@besnovatyj/tree-widget-core' (бандлится в assets/dist, см. esbuild.js)
 *
 * Пример использования:
 * ```php
 * <?= TreeWidget::widget([
 *     'dataSource' => new TreeDataSource(
 *         Menu::class,
 *         function($model) {
 *             return [
 *                 'title' => $model->name,
 *                 'url' => $model->url,
 *             ];
 *         }
 *     ),
 *     'endpoints' => [
 *         'loadChildren' => Url::to(['/menu/tree/load-children']),
 *         'createNode' => Url::to(['/menu/tree/create']),
 *         'updateNode' => Url::to(['/menu/tree/update']),
 *         'deleteNode' => Url::to(['/menu/tree/delete']),
 *         'moveNode' => Url::to(['/menu/tree/move']),
 *         'toggleStatus' => Url::to(['/menu/tree/toggle-status']),
 *     ],
 *     'permissions' => [
 *         'canCreate' => true,
 *         'canUpdate' => true,
 *         'canDelete' => true,
 *         'canMove' => true,
 *     ],
 *     'titleField' => 'title',
 * ]) ?>
 * ```
 */
class TreeWidget extends Widget
{
    /**
     * @var TreeDataSource Источник данных
     */
    public TreeDataSource $dataSource;

    /**
     * @var array API endpoints для CRUD операций
     * Required: createNode, updateNode, deleteNode, moveNode
     * Optional: loadChildren, toggleStatus, checkIntegrity
     */
    public array $endpoints = [];

    /**
     * @var array Права доступа
     *
     * ВАЖНО: это только UX-подсказка — прячет кнопки в виджете, но НЕ защищает операции.
     * Серверный enforcement — {@see controllers\TreeController::$checkAccess}.
     */
    public array $permissions = [
        'canCreate' => true,
        'canUpdate' => true,
        'canDelete' => true,
        'canMove' => true,
        'canToggleStatus' => true,
    ];

    /**
     * @var string Поле, используемое как заголовок узла
     */
    public string $titleField = 'name';

    /**
     * @var int|null ID конкретного дерева (для multi-tree)
     */
    public ?int $treeId = null;

    /**
     * @var array HTML опции контейнера
     */
    public array $containerOptions = [];

    /**
     * @var bool Включить persistence в localStorage
     */
    public bool $enablePersistence = true;

    /**
     * @var string Storage key для localStorage
     */
    public string $storageKey = 'tree-widget-state';

    /**
     * @var string Storage type ('localStorage', 'sessionStorage', 'memory')
     */
    public string $storageType = 'localStorage';

    /**
     * @var array|null Конфигурация форм
     * [
     *     'createFormClass' => MenuItemForm::class,
     *     'updateFormClass' => MenuItemForm::class,
     * ]
     */
    public ?array $forms = null;

    /**
     * @var array|null Конфигурация серверных форм
     * Format:
     * [
     *     'enabled' => true,
     *     'display' => 'modal', // 'modal' или 'bottomSheet'
     *     'errorStrategy' => 'both', // 'fieldErrors', 'htmlReplace', 'both'
     *     'operations' => [
     *         'create' => true,
     *         'edit' => true,
     *     ],
     *     'getFormUrl' => '/menu/form/get', // URL для получения формы (GET: mode, nodeId, parentId)
     * ]
     */
    public ?array $serverForms = null;

    /**
     * @var array UI настройки
     * Format:
     * [
     *     'locale' => 'ru',
     *     'texts' => [
     *         'create' => 'Создать',
     *         'edit' => 'Редактировать',
     *         ...
     *     ],
     *     'confirmDelete' => true,
     *     'deleteModes' => ['subtree', 'reparent'],
     * ]
     */
    public array $ui = [];

    /**
     * @var array Performance настройки
     * Format:
     * [
     *     'debounceMs' => 300,
     *     'throttleMs' => 100,
     * ]
     */
    public array $performance = [];

    /**
     * @var array Дополнительные JS опции
     */
    public array $jsOptions = [];

    /**
     * @inheritdoc
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();

        if (!isset($this->dataSource)) {
            throw new InvalidConfigException('Property "dataSource" must be set.');
        }

        if (empty($this->endpoints)) {
            throw new InvalidConfigException('Property "endpoints" must be set.');
        }

        $requiredEndpoints = ['createNode', 'updateNode', 'deleteNode', 'moveNode'];
        foreach ($requiredEndpoints as $endpoint) {
            if (!isset($this->endpoints[$endpoint])) {
                throw new InvalidConfigException("Endpoint '{$endpoint}' is required.");
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function run(): string
    {
        $this->registerAssets();

        $nodes = $this->dataSource->fetchTree($this->treeId);

        $config = $this->buildConfig($nodes);
        $configJson = Json::htmlEncode($config);

        $options = array_merge([
            'class' => 'ns-tree-widget-container',
            'id' => $this->getId(),
        ], $this->containerOptions);

        return Html::tag('div', '', array_merge($options, [
            'data-tree-config' => $configJson,
        ]));
    }

    /**
     * Построить конфигурацию для JS виджета
     */
    protected function buildConfig(array $nodes): array
    {
        $config = [
            'containerId' => $this->getId(),
            'dataSource' => [
                'type' => 'api',
                'initialData' => $nodes,
                'endpoints' => $this->endpoints,
            ],

            'permissions' => $this->permissions,
            'display' => [
                'titleField' => $this->titleField,
            ],
            'csrfToken' => \Yii::$app->request->csrfToken,
        ];

        // Storage
        if ($this->enablePersistence) {
            $config['storage'] = [
                'type' => $this->storageType,
                'key' => $this->storageKey . '-' . $this->getId(),
            ];
        }

        if ($this->forms !== null) {
            $config['forms'] = $this->forms;
        }

        // Server Forms
        if ($this->serverForms !== null) {
            $config['serverForms'] = $this->serverForms;
        }

        // UI
        if (!empty($this->ui)) {
            $config['ui'] = $this->ui;
        }

        // Performance
        if (!empty($this->performance)) {
            $config['performance'] = $this->performance;
        }

        // Дополнительные опции
        if (!empty($this->jsOptions)) {
            $config = array_merge($config, $this->jsOptions);
        }

        return $config;
    }

    /**
     * Зарегистрировать assets
     */
    protected function registerAssets(): void
    {
        TreeAsset::register($this->view);

        // Глобальный объект для хранения экземпляров виджетов
        $this->view->registerJs(
            'window.treeWidgetInstances = window.treeWidgetInstances || {};',
            \yii\web\View::POS_HEAD
        );

        // Автоинициализация виджетов происходит в самом бандле (autoInitAll)
        // Ничего дополнительного делать не нужно!
    }
}
