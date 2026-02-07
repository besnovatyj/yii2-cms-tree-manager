<?php

declare(strict_types=1);

namespace common\treeModule;

use common\treeModule\entities\Node;

/**
 * TreeDataSource - адаптер данных для TreeWidget
 *
 * Преобразует Yii2 ActiveRecord с NestedSetsBehavior в формат, понятный TypeScript виджету.
 *
 * *Возможности:**
 * - Преобразование AR моделей в TreeNodeDto
 * - Lazy loading children
 * - Кастомный node transformer
 * - Оптимизированные SELECT запросы
 * - Построение иерархии из плоского массива
 *
 * *Использование:**
 * ```php
 * $dataSource = new TreeDataSource(
 *      Menu::class,
 *      fn($model) => ['title' => $model->name],
 *      ['name', 'url'] // SELECT поля
 * );
 * ```
 *
 * @template T of Node
 */
class TreeDataSource
{
    /**
     * @var class-string<T> AR класс модели с NestedSetsBehavior
     */
    private string $modelClass;

    /**
     * @var callable|null Callback для кастомизации DTO узла
     * Signature: function(ActiveRecord $model): array
     */
    private $nodeTransformer;

    /**
     * @var array Дополнительные поля для выборки из БД
     */
    private array $selectFields = [];

    /**
     * @param class-string<T> $modelClass AR класс с NestedSetsBehavior
     * @param callable|null $nodeTransformer Callback для преобразования модели в DTO
     * @param array $selectFields Дополнительные поля для SELECT
     */
    public function __construct(
        string $modelClass,
        ?callable $nodeTransformer = null,
        array $selectFields = []
    ) {
        $this->modelClass = $modelClass;
        $this->nodeTransformer = $nodeTransformer;
        $this->selectFields = $selectFields;
    }

    /**
     * Загрузить все дерево
     *
     * @param int|null $treeId ID дерева (для multi-tree)
     * @return array Массив узлов в формате TreeNodeDto
     */
    public function fetchTree(?int $treeId = null): array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        $query = $modelClass::find();

        // ВАЖНО: не используем select() с NestedSetsBehavior,
        // так как это может нарушить работу behavior и lazy loading атрибутов
        // Загружаем все поля, трансформер выберет нужные

        // Фильтруем по дереву если указан
        if ($treeId !== null) {
            $query->andWhere(['tree' => $treeId]);
        }

        // Сортируем по lft
        $query->orderBy(['lft' => SORT_ASC]);

        $models = $query->all();

        return array_map([$this, 'modelToDto'], $models);
    }

    /**
     * Загрузить дочерние узлы (для lazy loading)
     *
     * @param int $parentId ID родительского узла
     * @return array Массив дочерних узлов
     */
    public function loadChildren(int $parentId): array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        $parent = $modelClass::findOne($parentId);
        if (!$parent) {
            return [];
        }

        // Получаем прямых потомков (depth = parent.depth + 1)
        $children = $modelClass::find()
            ->andWhere([
                '>', 'lft', $parent->lft
            ])
            ->andWhere([
                '<', 'rgt', $parent->rgt
            ])
            ->andWhere([
                'depth' => $parent->depth + 1
            ])
            ->andWhere([
                'tree' => $parent->tree
            ])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        return array_map([$this, 'modelToDto'], $children);
    }

    /**
     * Получить один узел по ID
     *
     * @param int $nodeId
     * @return array|null
     */
    public function getNode(int $nodeId): ?array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        $model = $modelClass::findOne($nodeId);
        if (!$model) {
            return null;
        }

        return $this->modelToDto($model);
    }

    /**
     * Преобразовать модель в DTO для TypeScript виджета
     *
     * @param Node $model
     * @return array TreeNodeDto
     */
    public function modelToDto(Node $model): array
    {
        // Базовая структура
        $dto = [
            'id' => $model->id,
            'parentId' => $model->depth > 0 ? $this->findParentId($model) : null,
            'rootId' => $this->findRootId($model),
            'lft' => $model->lft,
            'rgt' => $model->rgt,
            'depth' => $model->depth,
            'status' => $this->normalizeStatus($model->status ?? 0),
            'hasChildren' => ($model->rgt - $model->lft) > 1,
        ];

        // Если есть кастомный трансформер, применяем его
        if ($this->nodeTransformer !== null) {
            $customData = call_user_func($this->nodeTransformer, $model);
            $dto = array_merge($dto, $customData);
        } else {
            // Иначе добавляем все атрибуты модели
            foreach ($model->attributes as $key => $value) {
                if (!isset($dto[$key])) {
                    $dto[$key] = $value;
                }
            }
        }

        return $dto;
    }

    /**
     * Найти ID родителя (если есть)
     *
     * @param Node $model
     * @return int|null
     */
    private function findParentId(Node $model): ?int
    {
        if ($model->depth === 0) {
            return null;
        }

        /** @var Node $parent */
        $parent = $model->getParent()->one();

        return $parent?->id;
    }

    /**
     * Найти ID корневого узла
     *
     * @param Node $model
     * @return int
     */
    private function findRootId(Node $model): int
    {
        // В paulzi/yii2-nested-sets поле 'tree' содержит ID корня
        // Для корневых узлов tree === id
        return $model->tree ?? $model->id;
    }

    /**
     * Нормализовать статус в формат виджета
     *
     * @param int|string $status
     * @return string
     */
    private function normalizeStatus(int|string $status): string
    {
        // Преобразуем различные значения в 'active'/'inactive'
        if (is_numeric($status)) {
            return (int)$status === 1 ? 'active' : 'inactive';
        }

        if (is_string($status)) {
            $status = strtolower($status);
            if (in_array($status, ['1', 'active', 'enabled', 'yes'])) {
                return 'active';
            }
            if (in_array($status, ['0', 'inactive', 'disabled', 'no'])) {
                return 'inactive';
            }
        }

        return (string)$status;
    }

    /**
     * Создать билдер дерева для hierarchical формата
     *
     * @param array $nodes Плоский массив узлов
     * @return array Иерархический массив
     */
    public static function buildHierarchy(array $nodes): array
    {
        $tree = [];
        $lookup = [];

        // Индексируем узлы по ID
        foreach ($nodes as $node) {
            $node['children'] = [];
            $lookup[$node['id']] = $node;
        }

        // Строим дерево
        foreach ($lookup as $id => $node) {
            if ($node['parentId'] === null) {
                $tree[] = &$lookup[$id];
            } else {
                if (isset($lookup[$node['parentId']])) {
                    $lookup[$node['parentId']]['children'][] = &$lookup[$id];
                }
            }
        }

        return $tree;
    }
}
