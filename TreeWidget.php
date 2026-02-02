<?php

declare(strict_types=1);

namespace common\treeModule;

use common\treeModule\assets\TreeAsset;
use yii\base\InvalidConfigException;
use yii\base\Widget;
use yii\helpers\Html;
use yii\helpers\Json;

/**
 * TreeWidget - универсальный виджет для управления Nested Sets
 *
 * Использует TypeScript виджет из /app/common/treeWidget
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
     */
    public array $permissions = [
        'canCreate' => true,
        'canUpdate' => true,
        'canDelete' => true,
        'canMove' => true,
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
        return [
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
            'storage' => $this->enablePersistence ? [
                'type' => 'localStorage',
                'key' => $this->storageKey . '-' . $this->getId(),
            ] : null,
            'options' => $this->jsOptions,
        ];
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
