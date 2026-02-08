<?php

declare(strict_types=1);

namespace common\treeModule;

use InvalidArgumentException;
use yii\base\BaseObject;

/**
 * TreeModuleConfig - конфигурация для упрощённой интеграции
 * *Назначение:** Централизованная конфигурация для нескольких модулей
 *
 * TODO - Не доделано
 *
 * Позволяет сконфигурировать всё в одном месте:
 *
 * ```php
 * // config/main.php
 * return [
 *     'components' => [
 *         'treeConfig' => [
 *             'class' => TreeModuleConfig::class,
 *             'modules' => [
 *                 'menu' => [
 *                     'modelClass' => Menu::class,
 *                     'serviceClass' => MenuService::class,
 *                     'forms' => [
 *                         'createFormClass' => MenuItemForm::class,
 *                         'updateFormClass' => MenuItemForm::class,
 *                      ],
 *                     'titleField' => 'name',
 *                     'transformer' => fn($m) => ['title' => $m->name, 'url' => $m->url],
 *                     'selectFields' => ['field1', 'field2'],
 *                     'endpoints' => [
 *                         'baseUrl' => '/menu/tree',
 *                     ],
 *                     'permissions' => [
 *                          'canCreate' => true,
 *                          'canUpdate' => true,
 *                          'canDelete' => true,
 *                          'canMove' => true,
 *                      ],
 *                      'enablePersistence' => true,
 *                      'storageKey' => 'menu-tree',
 *                 ],
 *             ],
 *         ],
 *     ],
 * ];
 * ```
 *
 * Использование в контроллере:
 * ```php
 * $config = Yii::$app->treeConfig->getWidgetConfig('menu');
 * ```
 */
class TreeModuleConfig extends BaseObject
{
    /**
     * @var array Конфигурации для разных модулей
     * Format:
     * ```php
     * [
     *     'moduleName' => [
     *         'modelClass' => Menu::class,
     *         'serviceClass' => MenuService::class,
     *         'forms' => [
     *             'createFormClass' => MenuItemForm::class,
     *             'updateFormClass' => MenuItemForm::class,
     *         ],
     *         'titleField' => 'name',
     *         'transformer' => callable,
     *         'selectFields' => ['field1', 'field2'],
     *         'rootSortAttribute' => 'sort_order', // сортировка корней
     *         'endpoints' => [
     *             'baseUrl' => '/menu/tree',
     *             // OR explicitly:
     *             'loadChildren' => '/menu/tree/load-children',
     *             'createNode' => '/menu/tree/create',
     *             ...
     *         ],
     *         'permissions' => [
     *             'canCreate' => true,
     *             'canUpdate' => true,
     *             'canDelete' => true,
     *             'canMove' => true,
     *         ],
     *         'enablePersistence' => true,
     *         'storageKey' => 'menu-tree',
     *     ],
     * ]
     * ```
     */
    public array $modules = [];

    /**
     * Получить конфигурацию для модуля
     *
     * @param string $moduleName
     * @return array
     * @throws InvalidArgumentException
     */
    public function getConfig(string $moduleName): array
    {
        if (!isset($this->modules[$moduleName])) {
            throw new InvalidArgumentException("Tree module config for '$moduleName' not found");
        }

        $config = $this->modules[$moduleName];

        // Если endpoints заданы через baseUrl, генерируем остальные
        if (isset($config['endpoints']['baseUrl'])) {
            $baseUrl = rtrim($config['endpoints']['baseUrl'], '/');
            $config['endpoints'] = array_merge([
                'loadChildren' => $baseUrl . '/load-children',
                'createNode' => $baseUrl . '/create',
                'updateNode' => $baseUrl . '/update',
                'deleteNode' => $baseUrl . '/delete',
                'moveNode' => $baseUrl . '/move',
                'toggleStatus' => $baseUrl . '/toggle-status',
                'checkIntegrity' => $baseUrl . '/check-integrity',
            ], $config['endpoints']);

            unset($config['endpoints']['baseUrl']);
        }

        return $config;
    }

    /**
     * Получить TreeDataSource для модуля
     *
     * @param string $moduleName
     * @return TreeDataSource
     */
    public function getDataSource(string $moduleName): TreeDataSource
    {
        $config = $this->getConfig($moduleName);

        return new TreeDataSource(
            $config['modelClass'],
            $config['transformer'] ?? null,
            $config['selectFields'] ?? [],
            $config['rootSortAttribute'] ?? null
        );
    }

    /**
     * Получить конфигурацию для виджета
     *
     * @param string $moduleName
     * @param array $overrides Дополнительные опции
     * @return array
     */
    public function getWidgetConfig(string $moduleName, array $overrides = []): array
    {
        $config = $this->getConfig($moduleName);

        return array_merge([
            'dataSource' => $this->getDataSource($moduleName),
            'endpoints' => $config['endpoints'],
            'permissions' => $config['permissions'] ?? [],
            'titleField' => $config['titleField'] ?? 'name',
            'enablePersistence' => $config['enablePersistence'] ?? true,
            'storageKey' => $config['storageKey'] ?? $moduleName . '-tree',
        ], $overrides);
    }
}
